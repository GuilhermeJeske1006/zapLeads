<?php

namespace App\Services\WhatsApp\Contracts;

use App\Services\WhatsApp\WuapiException;

/**
 * A WhatsApp number linked as a device (an "account"). Sends are queued: the answer is the
 * message with status "queued", and sent/delivered/read/failed arrive later by webhook.
 *
 * Every method throws WuapiException when the API refuses or can't be reached.
 */
interface WhatsAppProvider
{
    /**
     * @param string $to E.164 ("+5547999998888") or a hidden number ("lid:2018437...")
     * @param array<string, string> $metadata returned on the message and in its webhooks
     * @return array<string, mixed> the message
     * @throws WuapiException
     */
    public function sendText(string $accountId, string $to, string $text, array $metadata = [], ?string $idempotencyKey = null): array;

    /**
     * @param 'image'|'video'|'audio'|'voice'|'document' $type
     * @param string $url public HTTPS URL; the provider downloads it
     * @param array<string, string> $metadata
     * @return array<string, mixed> the message
     * @throws WuapiException
     */
    public function sendMedia(string $accountId, string $to, string $type, string $url, ?string $caption = null, array $metadata = [], ?string $idempotencyKey = null): array;

    /** @return array<string, mixed> the account: status, qrCodeUrl, pairingCode, phone, disconnectReason... */
    public function getAccount(string $accountId): array;

    /**
     * @param array{country: string, city: string} $proxyLocation where the number's proxy exits
     * @param ?string $pairingPhone link with a pairing code instead of a QR code
     * @return array<string, mixed> the account, "initializing"
     */
    public function createAccount(string $name, array $proxyLocation, ?string $pairingPhone = null): array;

    /** Restarts the session; a lost link gets a new QR code. */
    public function reconnectAccount(string $accountId): array;

    /** Unlinks the phone and stops billing, keeping the account. */
    public function logoutAccount(string $accountId): array;

    /** Unlinks, deletes and stops billing. */
    public function deleteAccount(string $accountId): void;

    /** @return array{code: string, expiresAt: string} an 8-character code typed on the phone, valid about 160 s */
    public function requestPairingCode(string $accountId, string $phone): array;

    /**
     * @param array{messagesPerMinute?: int, firstContactPerMinute?: int, typing?: array<string, mixed>} $pacing merged over the stored one
     * @return array<string, mixed> the account
     */
    public function updatePacing(string $accountId, array $pacing): array;

    /**
     * Which numbers have WhatsApp. Asks WhatsApp through the account, which must be ready.
     *
     * @param list<string> $phones at most 50
     * @return list<array{phone: string, onWhatsApp: bool, contactId: ?string}>
     */
    public function checkNumbers(string $accountId, array $phones): array;

    /** @return list<array{country: string, countryName: string, city: string, cityName: string}> */
    public function proxyLocations(?string $query = null, ?string $country = null): array;
}
