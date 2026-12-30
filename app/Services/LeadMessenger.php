<?php

namespace App\Services;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Models\WhatsAppTemplate;
use Illuminate\Support\Facades\Log;

/**
 * Automatic messages to leads outside prospecting: the follow-up a day after a catalog visit and
 * the steps of "lead_capture" sequences. A number linked as a device (WuzAPI) sends free text
 * anytime. Only a legacy official-API number limits it to 24h after the contact's last message,
 * with the first approved template the text fills outside it, or nothing. What is sent shows in the chat.
 */
class LeadMessenger
{
    /** Outcomes of send(). */
    public const SENT = 'sent';
    public const TEMPLATE = 'template';
    public const NO_TEMPLATE = 'no_template';
    public const OPTED_OUT = 'opted_out';
    public const INVALID_PHONE = 'invalid_phone';
    public const NO_CHANNEL = 'no_channel';
    public const PAUSED = 'operation_paused';

    /**
     * $conversation: the one to write in, when it may be with another number of the lead's (a referral).
     *
     * @return string one of the outcome constants; only SENT and TEMPLATE queued a message
     */
    public function send(Lead $lead, string $text, ?string $imageUrl = null, ?Conversation $conversation = null, ?\Closure $beforeDispatch = null, string $purpose = 'prospecting'): string
    {
        if (!in_array($purpose, ['prospecting', 'callback', 'journey_follow_up'], true)) {
            throw new \InvalidArgumentException('Unsupported automatic message purpose');
        }
        if ($lead->empresa()->value('operacao_pausada_at')) {
            return self::PAUSED;
        }
        if ($lead->isOptedOut()) {
            return self::OPTED_OUT;
        }

        $phone = $conversation?->telefone_e164 ?? $lead->telefone_e164;
        if (!$phone) {
            return self::INVALID_PHONE;
        }

        $conversation ??= Conversation::forAutomation()->where('empresa_id', $lead->empresa_id)->where('telefone_e164', $phone)->latest('last_message_at')->first();
        if ($reason = app(\App\Services\Prospecting\ContactEligibility::class)->reason($lead, $conversation, in_array($purpose, ['prospecting', 'journey_follow_up'], true))) {
            return $reason;
        }
        if ($conversation?->status === 'blocked') {
            return self::OPTED_OUT;
        }

        $channel = $this->channelFor($lead, $conversation);
        if (!$channel || $channel->isManual()) {
            return self::NO_CHANNEL;
        }

        $template = null;
        if ($channel->hasSessionWindow() && !$conversation?->isSessionOpen()) {
            $template = WhatsAppTemplate::firstFilled($lead->empresa->whatsappTemplates()->usable()->orderBy('id')->get(), $lead, $text);

            if ($template === null) {
                Log::info('Lead message not sent: 24h session closed and no approved template fits', ['lead_id' => $lead->id]);
                return self::NO_TEMPLATE;
            }
        }

        // A template carries only its own text: the image goes only inside the session.
        $body = $template ? $template['template']->render($template['variables']) : $text;
        $image = $template ? null : $imageUrl;

        $conversation ??= Conversation::firstOrCreate([
            'empresa_id'          => $lead->empresa_id,
            'channel_scope_id'    => $channel->agent_id ? $channel->id : 0,
            'telefone_e164'       => $phone,
        ], [
            'telefone'            => $phone,
            'lead_id'             => $lead->id,
            'nome_contato'        => $lead->nome,
            'status'              => 'active',
            'whatsapp_channel_id' => $channel->id,
        ]);
        $conversation->fill([
            'whatsapp_channel_id' => $channel->id,
            'lead_id'             => $conversation->lead_id ?? $lead->id,
            'last_message'        => $body,
            'last_message_at'     => now(),
        ])->save();

        $message = Message::create([
            'conversation_id'   => $conversation->id,
            'sender'            => 'user',
            'message'           => $body,
            'type'              => $image ? 'image' : 'text',
            'media_url'         => $image,
            'status'            => 'sending',
            'content_sid'       => $template['template']->content_sid ?? null,
            'content_variables' => $template['variables'] ?? null,
            'automation_purpose' => $purpose,
        ]);

        $beforeDispatch?->__invoke($message);
        SendWhatsAppMessageJob::dispatch($message)->afterCommit();

        return $template ? self::TEMPLATE : self::SENT;
    }

    /** The number the contact already talks to, or the empresa's default; channels of the empresa that can send only. */
    private function channelFor(Lead $lead, ?Conversation $conversation): ?WhatsAppChannel
    {
        $current = $conversation?->whatsappChannel;
        if ($current && $current->canSend() && (int) $current->empresa_id === (int) $lead->empresa_id) {
            return $current;
        }

        return $conversation?->channel_scope_id ? null : $lead->empresa->defaultChannel();
    }
}
