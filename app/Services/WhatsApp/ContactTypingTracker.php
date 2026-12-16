<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\WhatsAppChannel;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;

/**
 * Tracks whether a WhatsApp contact is currently typing (or recording audio) so AutoRespondJob
 * waits for them to finish instead of cutting across their next message.
 */
class ContactTypingTracker
{
    /** WhatsApp refreshes "composing" roughly every 20-25s; expire shortly after if "paused" is missed. */
    public const TTL_SECONDS = 35;

    public function markTyping(WhatsAppChannel $channel, string $contact, bool $typing): void
    {
        $key = $this->key($channel->empresa_id, $contact, $channel->empresa?->country ?? 'BR');
        if ($key === null) {
            return;
        }

        if ($typing) {
            Cache::put($key, now()->timestamp, now()->addSeconds(self::TTL_SECONDS));
        } else {
            Cache::forget($key);
        }
    }

    public function clearForConversation(Conversation $conversation): void
    {
        $contact = $conversation->telefone_e164 ?? $conversation->telefone;
        $key = $this->key($conversation->empresa_id, (string) $contact, $conversation->empresa?->country ?? 'BR');
        if ($key !== null) {
            Cache::forget($key);
        }
    }

    public function isTyping(Conversation $conversation): bool
    {
        $contact = $conversation->telefone_e164 ?? $conversation->telefone;
        $key = $this->key($conversation->empresa_id, (string) $contact, $conversation->empresa?->country ?? 'BR');

        return $key !== null && Cache::has($key);
    }

    private function key(int $empresaId, string $contact, string $region): ?string
    {
        $contact = trim($contact);
        if ($contact === '') {
            return null;
        }

        $normalized = Phone::isLid($contact)
            ? $contact
            : (Phone::canonical($contact, $region) ?? $contact);

        return "contact_typing:{$empresaId}:{$normalized}";
    }
}
