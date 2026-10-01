<?php

namespace App\Services\WhatsApp;

use App\Events\MessageStatusUpdated;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\ChannelHealthService;
use App\Services\InboundMessageService;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;

/**
 * One signed wuapi webhook event (already deduplicated): an inbound message, the delivery status of
 * one we sent, or the link state of a number. Each lands only on the empresa whose channel owns the
 * wuapi account; an unknown account is dropped, never routed to another empresa.
 */
class WuapiEventHandler
{
    public const EVENTS = [
        'message.received', 'message.sent', 'message.delivered', 'message.read', 'message.failed',
        'account.qr_code_issued', 'account.pairing_code_issued', 'account.connected', 'account.disconnected', 'account.failed',
    ];

    /** Received media carries no text of its own: the chat shows what it was. */
    private const MEDIA_TYPES = ['image', 'video', 'audio', 'voice', 'document', 'sticker', 'location', 'contact', 'contacts'];

    public function __construct(
        private readonly InboundMessageService $inbound,
        private readonly ChannelHealthService $health,
    ) {}

    /** @param array<string, mixed> $object the event's data.object (a message or an account) */
    public function handle(string $type, array $object): void
    {
        match (true) {
            $type === 'message.received'                  => $this->messageReceived($object),
            str_starts_with($type, 'message.')            => $this->messageStatus(substr($type, strlen('message.')), $object),
            str_starts_with($type, 'account.')            => $this->account($object),
            default                                       => null,
        };
    }

    /** @param array<string, mixed> $message */
    private function messageReceived(array $message): void
    {
        // Groups, channels, reactions (they'd count as replies and wake the bot) and imported history stay out.
        if (($message['chatType'] ?? null) !== 'direct'
            || ($message['direction'] ?? null) !== 'inbound'
            || ($message['source'] ?? null) === 'history'
            || ($message['type'] ?? null) === 'reaction') {
            return;
        }

        $channel = $this->channelOf($message['accountId'] ?? null);
        if (!$channel) {
            Log::warning('wuapi inbound for an account without channel, dropping', ['account_id' => $message['accountId'] ?? null]);
            return;
        }

        $from = trim((string) ($message['from'] ?? ''));
        $contact = Phone::isLid($from) ? strtolower($from) : Phone::canonical($from, $channel->empresa?->country ?? 'BR');
        if ($contact === null) {
            Log::warning('wuapi inbound from an unreadable sender, dropping', ['message_id' => $message['id'] ?? null]);
            return;
        }

        $this->inbound->store(
            $channel,
            $contact,
            $this->textOf($message, $channel),
            isset($message['id']) ? (string) $message['id'] : null,
            isset($message['profileName']) ? mb_substr((string) $message['profileName'], 0, 255) : null,
        );
    }

    /**
     * sent|delivered|read|failed of a message we sent. Messages sent from the phone itself also
     * come as "sent": they match nothing here and are ignored.
     *
     * @param array<string, mixed> $message
     */
    private function messageStatus(string $status, array $message): void
    {
        if (!in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }

        $channel = $this->channelOf($message['accountId'] ?? null);
        $outbound = $channel ? $this->outboundOf($channel, $message) : null;
        if (!$outbound) {
            return;
        }

        // The webhook may beat the job that stores the id; metadata.message_id found the row.
        if ($outbound->provider_message_id === null && !empty($message['id'])) {
            $outbound->update(['provider_message_id' => (string) $message['id']]);
        }

        $errorCode = $status === 'failed' ? mb_substr((string) ($message['error']['code'] ?? 'send_failed'), 0, 40) : null;

        if ($outbound->advanceStatus($status, $errorCode)) {
            broadcast(new MessageStatusUpdated($outbound));
        }
    }

    /** @param array<string, mixed> $account */
    private function account(array $account): void
    {
        $channel = $this->channelOf($account['id'] ?? null);
        if (!$channel) {
            Log::info('wuapi account event without channel, ignoring', ['account_id' => $account['id'] ?? null]);
            return;
        }

        $this->health->applyAccount($channel, $account);
    }

    private function channelOf(mixed $accountId): ?WhatsAppChannel
    {
        if (!is_string($accountId) || $accountId === '') {
            return null;
        }

        return WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_WUAPI)
            ->where('wuapi_account_id', $accountId)
            ->with('empresa')
            ->first();
    }

    /**
     * Our message by wuapi's id, or by the id we sent in metadata. It must belong to the empresa of
     * the account that sent it.
     *
     * @param array<string, mixed> $message
     */
    private function outboundOf(WhatsAppChannel $channel, array $message): ?Message
    {
        $outbound = !empty($message['id']) ? Message::where('provider_message_id', (string) $message['id'])->first() : null;

        $metadataId = $message['metadata']['message_id'] ?? null;
        if (!$outbound && is_numeric($metadataId)) {
            $outbound = Message::find((int) $metadataId);
        }

        if ($outbound && (int) $outbound->conversation?->empresa_id !== (int) $channel->empresa_id) {
            Log::warning('wuapi status for a message of another empresa, ignoring', ['message_id' => $outbound->id, 'whatsapp_channel_id' => $channel->id]);
            return null;
        }

        return $outbound;
    }

    /** @param array<string, mixed> $message */
    private function textOf(array $message, WhatsAppChannel $channel): string
    {
        $text = trim((string) ($message['text'] ?? ''));
        if ($text !== '') {
            return $text;
        }

        $type = (string) ($message['type'] ?? '');
        $key = in_array($type, self::MEDIA_TYPES, true) ? "messages.inbound_media_{$type}" : 'messages.inbound_media_other';

        return __($key, [], $channel->empresa?->locale ?: 'pt_BR');
    }
}
