<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;
use App\Services\Operations\KillSwitchService;

/** A recipient's current eligibility, checked both when scheduling and immediately before sending. */
class ContactEligibility
{
    public function __construct(private readonly ContactPermissionService $permissions) {}

    public function reason(Lead $lead, ?Conversation $conversation = null, bool $requiresPermission = true, bool $manual = false): ?string
    {
        $lead = $lead->fresh();
        if ($conversation && (int) $conversation->empresa_id !== (int) $lead->empresa_id) {
            return 'recipient_mismatch';
        }
        $conversation = $conversation?->fresh() ?? ($lead->telefone_e164
            ? Conversation::forAutomation()->where('empresa_id', $lead->empresa_id)->where('telefone_e164', $lead->telefone_e164)->first()
            : null);
        $phone = $conversation?->telefone_e164 ?? $lead->telefone_e164;

        if (!$manual) {
            if ($lead->empresa()->value('operacao_pausada_at')) {
                return 'operation_paused';
            }
            if (!app(KillSwitchService::class)->permitsAutomation($lead->empresa, KillSwitchService::SCOPE_PROSPECTING)) {
                return 'project_operation_blocked';
            }
        }
        if (!$phone) {
            return 'invalid_phone';
        }
        // Each number has its own thread with the contact: a block on any of them counts.
        if ($lead->isOptedOut() || $conversation?->status === 'blocked'
            || Conversation::where('empresa_id', $lead->empresa_id)->where('telefone_e164', $phone)->where('status', 'blocked')->exists()) {
            return 'opted_out';
        }
        if ($conversation && ($manual ? $conversation->automation_mode !== 'bot' : !$conversation->botMayReply())) {
            return 'human_takeover';
        }
        if (in_array($lead->status, ['descartado', 'convertido'], true)) {
            return 'lead_moved';
        }
        if ($lead->cnpj_match_status === 'ambiguo') {
            return 'identity_ambiguous';
        }
        if ($requiresPermission && $this->permissions->blocks($lead->empresa_id, $phone)) {
            return 'permission_required';
        }
        if ($requiresPermission && $lead->enriched_at?->lt(now()->subDays(config('prospecting.contact_valid_days')))) {
            $contact = $lead->contacts()->where('valor_e164', $phone)->first();
            if (!$contact?->verificado_em || $contact->verificado_em->lt(now()->subDays(config('prospecting.contact_valid_days')))) {
                return 'contact_stale';
            }
        }

        return null;
    }

    public function assert(Lead $lead, ?Conversation $conversation = null, bool $manual = false): void
    {
        if ($reason = $this->reason($lead, $conversation, manual: $manual)) {
            throw new OutreachException($reason);
        }
    }
}
