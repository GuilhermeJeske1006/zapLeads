<?php

namespace App\Services\Prospecting;

use App\Models\Message;
use App\Models\ScheduledCallback;
use App\Services\Agency\ProjectDeployment;
use App\Services\Operations\KillSwitchService;
use App\Support\Phone;

/** Final guard at the provider boundary, including messages already waiting in a queue. */
class OutboundMessagePolicy
{
    public function reason(Message $message, int $empresaId, string $phone): ?string
    {
        $message = $message->fresh();
        $conversation = $message->conversation;
        // A hidden number (LID, business-scoped id) has no E.164: the conversation's own id is its address.
        $address = $conversation->telefone_e164
            ?? (Phone::isLid($conversation->telefone) ? $conversation->telefone : null);
        if ((int) $conversation->empresa_id !== $empresaId || $address !== $phone) {
            return 'recipient_mismatch';
        }
        $draft = $message->outreach_draft_id ? \App\Models\OutreachDraft::find($message->outreach_draft_id) : null;
        $manualProspecting = $draft !== null && (bool) $draft->manual;
        if ((!$manualProspecting && $conversation->empresa?->operacao_pausada_at) || $conversation->status === 'blocked') {
            return 'operation_paused';
        }
        $purpose = $message->automation_purpose ?? ($draft ? 'prospecting' : null);
        if ($purpose === null) {
            return $message->ai_generated ? 'legacy_automation_review' : null;
        }
        $deployment = app(ProjectDeployment::class);
        $reply = in_array($purpose, ['reply', 'handover', 'audio_not_heard'], true);
        if (($reply && !$deployment->permitsReply($conversation, $message->reply_to_message_id))
            || (!$reply && !$manualProspecting && !$deployment->permitsAutomation($conversation->empresa, KillSwitchService::SCOPE_PROSPECTING))) {
            return 'project_operation_blocked';
        }
        if ($reply && $message->reply_to_message_id
            && $conversation->messages()->where('sender', 'lead')->where('id', '>', $message->reply_to_message_id)->exists()) {
            return 'contact_replied';
        }
        if ($manualProspecting) {
            if ($conversation->automation_mode !== 'bot') {
                return 'human_takeover';
            }
        } elseif (!$conversation->botMayReply($purpose === 'handover')) {
            return 'human_takeover';
        }
        $lead = $draft?->lead ?? $conversation->lead;
        if ($lead && ((int) $lead->empresa_id !== $empresaId || $lead->isOptedOut())) {
            return 'opted_out';
        }
        if ($purpose === 'prospecting') {
            // An approach still in the queue must not cross what the contact wrote meanwhile, on any number.
            if ($draft && ProspectingPlaybook::forConversation($conversation) && $conversation->telefone_e164
                && Message::where('sender', 'lead')->where('created_at', '>=', $draft->created_at)
                    ->whereHas('conversation', fn ($q) => $q->where('empresa_id', $empresaId)->where('telefone_e164', $phone))
                    ->exists()) {
                return 'contact_replied';
            }
            if (!$lead || ($draft && $lead->telefone_e164 !== $phone)) {
                return 'recipient_mismatch';
            }
            if ($conversation->whatsappChannel?->isOfficial()) {
                return 'official_channel';
            }
            if ($conversation->whatsappChannel?->isProspectingPaused()) {
                return 'channel_paused';
            }

            return app(ContactEligibility::class)->reason($lead, $conversation, manual: $manualProspecting);
        }
        if ($purpose === \App\Services\PostSale\PostSaleJourney::PURPOSE) {
            // Post-sale leaves from the official number only, to a customer still on contract.
            if (!$conversation->whatsappChannel?->isOfficial()) {
                return 'not_official_channel';
            }
            if (!$conversation->empresa?->pos_venda_ativo) {
                return 'post_sale_disabled';
            }
            if (app(ContactPermissionService::class)->blocks($empresaId, $phone, \App\Models\ContactPermission::PURPOSE_OPERATIONAL)) {
                return 'permission_required';
            }
            if (\App\Models\HandoffCase::open()->where('conversation_id', $conversation->id)->exists()) {
                return 'handoff_open';
            }
            $cliente = \App\Models\VeddiCliente::where('empresa_id', $empresaId)->where('telefone_e164', $phone)->first();

            return !$cliente || $cliente->etapa === \App\Models\VeddiCliente::ETAPA_CANCELADO ? 'customer_cancelled' : null;
        }
        if ($purpose !== 'meeting_reminder' && !$conversation->empresa?->bot_ativo) {
            return 'bot_disabled';
        }
        // "Are you still there?" must not follow an answer that arrived while it was queued.
        if ($purpose === 'silence_nudge' && $conversation->messages()->where('sender', 'lead')->where('id', '>', $message->id)->exists()) {
            return 'contact_replied';
        }
        if ($purpose === 'journey_follow_up') {
            // A take-up must not follow an answer that arrived while it was queued, nor leave by the front desk.
            if ($conversation->messages()->where('sender', 'lead')->where('id', '>', $message->id)->exists()) {
                return 'contact_replied';
            }
            if ($conversation->whatsappChannel?->isOfficial()) {
                return 'official_channel';
            }
            if (app(ContactPermissionService::class)->blocks($empresaId, $phone)) {
                return 'permission_required';
            }
        }
        if ($purpose === 'meeting_reminder') {
            $meeting = \App\Models\Meeting::where('empresa_id', $empresaId)->find($message->meeting_id);
            if (!$meeting || $meeting->status !== \App\Models\Meeting::SCHEDULED || $meeting->starts_at->lte(now())
                || (int) $meeting->lead_id !== (int) $lead?->id
                || ($meeting->conversation_id && (int) $meeting->conversation_id !== (int) $conversation->id)) {
                return 'meeting_cancelled';
            }
        }
        if ($purpose === 'callback') {
            $callback = ScheduledCallback::where('message_id', $message->id)->first();
            if (!$callback || $callback->status !== 'queued' || !$callback->conversation?->botMayReply()
                || $callback->recipient_phone !== $phone || $callback->lead?->status === 'descartado'
                || $callback->due_at?->lt(now()->subHours(config('prospecting.max_callback_lateness_hours')))) {
                return 'callback_cancelled';
            }
            if ($phone !== $callback->conversation->telefone_e164) {
                // A callback to another number is a first contact with that person.
                if ($conversation->whatsappChannel?->isOfficial()) {
                    return 'official_channel';
                }
                if (app(ContactPermissionService::class)->blocks($empresaId, $phone)) {
                    return 'permission_required';
                }
            }
        }

        return null;
    }
}
