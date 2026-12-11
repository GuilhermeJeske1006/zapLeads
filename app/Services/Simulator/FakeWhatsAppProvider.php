<?php

namespace App\Services\Simulator;

use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;

/**
 * The simulator's WhatsApp: accepts every message and sends none. No method here may reach a
 * server, it is what keeps a simulation from messaging a real person.
 */
final class FakeWhatsAppProvider implements WhatsAppProvider
{
    public function sendText(WhatsAppChannel $channel, string $to, string $text, string $messageId): array
    {
        return ['id' => $messageId, 'status' => 'delivered'];
    }

    /** Nobody is watching: the simulator doesn't wait. */
    public function typing(WhatsAppChannel $channel, string $to, bool $on): bool
    {
        return false;
    }

    public function sendMedia(WhatsAppChannel $channel, string $to, string $type, string $url, ?string $caption, string $messageId): array
    {
        return ['id' => $messageId, 'status' => 'delivered'];
    }

    public function createAccount(string $name, string $token, string $hmacKey): array
    {
        return ['id' => 'simulador'];
    }

    public function connect(WhatsAppChannel $channel): void {}

    public function getAccount(WhatsAppChannel $channel): array
    {
        return ['connected' => true, 'loggedIn' => true, 'qrCodeUrl' => null, 'phone' => $channel->numero];
    }

    public function getProfileName(WhatsAppChannel $channel): ?string
    {
        return $channel->profile_name;
    }

    public function requestPairingCode(WhatsAppChannel $channel, string $phone): string
    {
        return '';
    }

    public function logoutAccount(WhatsAppChannel $channel): void {}

    public function deleteAccount(WhatsAppChannel $channel): void {}

    /** Every number has a personal WhatsApp. */
    public function checkNumbers(WhatsAppChannel $channel, array $phones): array
    {
        return array_map(fn (string $phone) => [
            'phone' => $phone, 'onWhatsApp' => true, 'contactId' => null, 'businessName' => null,
        ], $phones);
    }
}
