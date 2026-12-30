<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Services\Prospecting\OutreachService;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;

/**
 * A message someone typed on the linked phone itself (WhatsApp app or WhatsApp Web), which WuzAPI
 * reports as "IsFromMe". It goes into the conversation so the chat shows everything the number
 * says, and the bot stops answering that contact until someone hands it back: it never talks over
 * a person. Messages this system sent carry the id we gave them and are not recorded twice.
 *
 * A first message sent by hand from the review queue ("Enviei pelo meu WhatsApp") is recorded
 * but leaves the bot on: that send was meant for the bot to carry on.
 */
class PhoneSentMessage
{
    public function record(WhatsAppChannel $channel, string $contact, string $text, ?string $providerMessageId): ?Message
    {
        $empresa = $channel->empresa;
        if ($empresa === null || $this->isOwnNumber($channel, $contact)) {
            return null;
        }

        if ($providerMessageId !== null && Message::where('provider_message_id', $providerMessageId)
            ->onChannel($channel)
            ->exists()) {
            return null;
        }

        $identity = Phone::isLid($contact) ? ['telefone' => $contact] : ['telefone_e164' => $contact];
        $threads = Conversation::where('empresa_id', $empresa->id);
        $scoped = (clone $threads)->where('channel_scope_id', $channel->id)->where($identity)->first();
        $scopeId = $channel->isManual() || $channel->agent_id || $scoped ? $channel->id : 0;

        $conversation = $scoped ?? (clone $threads)->where('channel_scope_id', $scopeId)->where($identity)->first();
        $conversation ??= Conversation::firstOrCreate(
            ['empresa_id' => $empresa->id, 'channel_scope_id' => $scopeId, ...$identity],
            [
                'telefone'            => $contact,
                'automation_mode'     => $channel->isManual() ? 'human' : 'bot',
                'whatsapp_channel_id' => $channel->id,
                'status'              => (clone $threads)->where($identity)->where('status', 'blocked')->exists() ? 'blocked' : 'active',
            ]
        );

        $handSentOutreach = $this->isHandSentOutreach($empresa->id, $text);
        $handOff = !$channel->isManual() && !$handSentOutreach;

        $message = DB::transaction(function () use ($conversation, $channel, $text, $providerMessageId, $handOff) {
            $conversation = Conversation::lockForUpdate()->findOrFail($conversation->id);
            if ($providerMessageId !== null && $conversation->messages()->where('provider_message_id', $providerMessageId)->exists()) {
                return null;
            }

            $message = $conversation->messages()->create([
                'sender'              => 'user',
                'message'             => $text,
                'type'                => 'text',
                'status'              => 'sent',
                'provider_message_id' => $providerMessageId,
                'origem'              => Message::ORIGEM_CELULAR,
                'whatsapp_channel_id' => $channel->id,
            ]);

            if ($conversation->channel_scope_id || $channel->canSend() || !$conversation->whatsappChannel?->canSend()) {
                $conversation->whatsapp_channel_id = $channel->id;
            }
            // Whoever answered on the phone has read what came before.
            $conversation->fill(['last_message' => $text, 'last_message_at' => now(), 'unread_count' => 0])->save();

            if ($handOff && $conversation->status !== 'blocked' && in_array($conversation->automation_mode, ['bot', 'awaiting_human'], true)) {
                $conversation->takeOver();
            }

            return $message;
        });

        if ($message !== null && ($lead = $this->leadOf($conversation))) {
            if (!$channel->isManual()) {
                $lead->markApproached();
            }
            // Someone already wrote to them: the queued cold introduction would arrive as a second one.
            if (!$handSentOutreach) {
                app(OutreachService::class)->cancelColdFirstMessage($lead);
            }
        }

        return $message;
    }

    /** A note to self (the chat with the number's own phone) is not a conversation with a contact. */
    private function isOwnNumber(WhatsAppChannel $channel, string $contact): bool
    {
        $own = Phone::canonical((string) $channel->numero, $channel->empresa?->country ?? 'BR');

        return $own !== null && $own === $contact;
    }

    /** The text of a first message the user marked as sent from their own WhatsApp in the last hours. */
    private function isHandSentOutreach(int $empresaId, string $text): bool
    {
        $normalized = self::normalize($text);

        return OutreachDraft::where('empresa_id', $empresaId)
            ->where('manual', true)
            ->where('status', 'sent')
            ->where('sent_at', '>=', now()->subHours(12))
            ->pluck('texto_final')
            ->contains(fn ($sent) => self::normalize((string) $sent) === $normalized);
    }

    private static function normalize(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim($text)));
    }

    private function leadOf(Conversation $conversation): ?Lead
    {
        if ($conversation->lead_id) {
            return $conversation->lead;
        }

        return $conversation->telefone_e164
            ? Lead::where('empresa_id', $conversation->empresa_id)->where('telefone_e164', $conversation->telefone_e164)->first()
            : null;
    }
}
