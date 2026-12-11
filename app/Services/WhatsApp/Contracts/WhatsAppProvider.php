<?php

namespace App\Services\WhatsApp\Contracts;

use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\WuzapiException;

/**
 * A WhatsApp number linked as a device (an instance with its own credentials, kept on its channel).
 * Delivery and read receipts, inbound messages and link changes arrive later by webhook.
 *
 * Every method throws WuzapiException when the server refuses or can't be reached.
 */
interface WhatsAppProvider
{
    /**
     * @param string $to E.164 ("+5547999998888") or a hidden number ("lid:2018437...")
     * @param string $messageId the id the message gets on WhatsApp: receipts come back with it
     * @return array{id: string, status: string} the message, "sent" once WhatsApp accepted it
     * @throws WuzapiException
     */
    public function sendText(WhatsAppChannel $channel, string $to, string $text, string $messageId): array;

    /**
     * Shows ($on) or takes back the "typing…" indicator the contact sees.
     *
     * @return bool whether the contact can see it: false means there is nothing to wait for
     * @throws WuzapiException
     */
    public function typing(WhatsAppChannel $channel, string $to, bool $on): bool;

    /**
     * @param 'image' $type
     * @param string $url public URL the server downloads
     * @return array{id: string, status: string}
     * @throws WuzapiException
     */
    public function sendMedia(WhatsAppChannel $channel, string $to, string $type, string $url, ?string $caption, string $messageId): array;

    /**
     * A new instance, with the token it authenticates with and the key its webhooks are signed with.
     *
     * @return array{id: string}
     */
    public function createAccount(string $name, string $token, string $hmacKey): array;

    /** Starts the session: a number not linked yet gets a QR code. */
    public function connect(WhatsAppChannel $channel): void;

    /** @return array{connected: bool, loggedIn: bool, qrCodeUrl: ?string, phone: ?string} */
    public function getAccount(WhatsAppChannel $channel): array;

    /** The linked sender's WhatsApp display name, never the instance label or a recipient's name. */
    public function getProfileName(WhatsAppChannel $channel): ?string;

    /** @return string the code typed on the phone ("Link with phone number instead") */
    public function requestPairingCode(WhatsAppChannel $channel, string $phone): string;

    /** Unlinks the phone; connecting again asks for a new QR code. */
    public function logoutAccount(WhatsAppChannel $channel): void;

    /** Deletes the instance and its session. */
    public function deleteAccount(WhatsAppChannel $channel): void;

    /**
     * Which numbers have WhatsApp. Asks WhatsApp through the instance, which must be linked.
     *
     * @param list<string> $phones E.164, at most 50
     * @return list<array{phone: string, onWhatsApp: bool, contactId: ?string, businessName: ?string}>
     *         businessName: the WhatsApp Business profile name, null for a personal account
     */
    public function checkNumbers(WhatsAppChannel $channel, array $phones): array;
}
