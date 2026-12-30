<?php

namespace App\Services\WhatsApp;

use App\Events\MessageStatusUpdated;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\InboundMessageService;
use App\Support\VCard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One signed WuzAPI webhook event of a channel's instance: an inbound message, a delivery or read
 * receipt of one we sent, or a change in the number's link.
 */
class WuzapiEventHandler
{
    /** Link events => why it dropped (null: read the state, nothing to explain). */
    public const CONNECTION_EVENTS = [
        'Connected'      => null,
        'PairSuccess'    => null,
        'QR'             => null,
        'Disconnected'   => null,
        'StreamError'    => null,
        'LoggedOut'      => 'logged_out',
        'TemporaryBan'   => 'temporary_ban',
        'QRTimeout'      => 'qr_timeout',
        'ClientOutdated' => 'client_outdated',
        'ConnectFailure' => 'connect_failure',
    ];

    /** WhatsApp message part => what the chat shows when it has no text. */
    private const MEDIA = [
        'imageMessage'         => 'image',
        'videoMessage'         => 'video',
        'ptvMessage'           => 'video',
        'audioMessage'         => 'audio',
        'documentMessage'      => 'document',
        'stickerMessage'       => 'sticker',
        'locationMessage'      => 'location',
        'liveLocationMessage'  => 'location',
        'contactMessage'       => 'contact',
        'contactsArrayMessage' => 'contacts',
    ];

    /**
     * Where the text is in what business accounts send (automatic menus and greetings) and in the
     * answers tapped on a button or a list: without it the reply would be dropped.
     */
    private const INTERACTIVE_TEXT = [
        'buttonsResponseMessage.Response.SelectedDisplayText',
        'buttonsResponseMessage.selectedDisplayText',
        'listResponseMessage.title',
        'templateButtonReplyMessage.selectedDisplayText',
        'interactiveResponseMessage.body.text',
        'buttonsMessage.contentText',
        'templateMessage.hydratedTemplate.hydratedContentText',
        'templateMessage.hydratedFourRowTemplate.hydratedContentText',
        'templateMessage.Format.HydratedFourRowTemplate.hydratedContentText',
        'templateMessage.Format.InteractiveMessageTemplate.body.text',
        'listMessage.description',
        'listMessage.title',
        'interactiveMessage.body.text',
    ];

    public function __construct(
        private readonly InboundMessageService $inbound,
        private readonly ChannelLinker $linker,
        private readonly ContactTypingTracker $typing,
    ) {}

    /**
     * Deliveries may repeat: messages and receipts are handled once per this key. Link events
     * just read the state again, so they need none.
     *
     * @param array<string, mixed> $payload
     */
    public static function dedupeKey(WhatsAppChannel $channel, array $payload): ?string
    {
        $event = is_array($payload['event'] ?? null) ? $payload['event'] : [];

        return match ($payload['type'] ?? null) {
            'Message'     => !empty($event['Info']['ID']) ? "wuzapi-evt:{$channel->id}:msg:{$event['Info']['ID']}" : null,
            'ReadReceipt' => "wuzapi-evt:{$channel->id}:rcpt:" . ($payload['state'] ?? '') . ':' . md5(json_encode($event['MessageIDs'] ?? [])),
            default       => null,
        };
    }

    /** @param array<string, mixed> $payload */
    public function handle(WhatsAppChannel $channel, array $payload): void
    {
        $type = (string) ($payload['type'] ?? '');
        $event = is_array($payload['event'] ?? null) ? $payload['event'] : [];

        match (true) {
            $type === 'PushNameSetting' => $this->profileNameChanged($channel, $event['Action']['name'] ?? $event['Action']['Name'] ?? null),
            $type === 'Message'                                         => $this->messageReceived($channel, $event, $payload),
            $type === 'ChatPresence'                                    => $this->chatPresence($channel, $event, $payload),
            $type === 'ReadReceipt'                                     => $this->receipt($channel, (string) ($payload['state'] ?? ''), $event),
            array_key_exists($type, self::CONNECTION_EVENTS)            => $this->linkChanged($channel, self::CONNECTION_EVENTS[$type]),
            default                                                     => null,
        };
    }

    private function profileNameChanged(WhatsAppChannel $channel, mixed $name): void
    {
        if (is_string($name) && trim($name) !== '') {
            $channel->update(['profile_name' => mb_substr(trim($name), 0, 255)]);
            Cache::put("whatsapp-profile:{$channel->id}", true, now()->addMinutes(5));
        }
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, mixed> $payload the whole delivery: WuzAPI puts the media beside the event
     */
    private function messageReceived(WhatsAppChannel $channel, array $event, array $payload): void
    {
        $info = is_array($event['Info'] ?? null) ? $event['Info'] : [];
        $message = is_array($event['Message'] ?? null) ? $event['Message'] : [];

        // Groups, reactions (they'd count as replies and wake the bot), edits and deletions.
        if (!empty($info['IsGroup'])
            || ($info['Type'] ?? null) === 'reaction'
            || isset($message['reactionMessage']) || isset($message['protocolMessage'])) {
            if (!empty($info['IsFromMe'])) {
                $this->profileNameChanged($channel, $info['PushName'] ?? null);
            }

            return;
        }

        if (!empty($info['IsFromMe'])) {
            $this->profileNameChanged($channel, $info['PushName'] ?? null);
            $this->sentFromPhone($channel, $info, $message);

            return;
        }

        $contact = $this->contactOf($info);
        if ($contact === null) {
            return;
        }

        $locale = $channel->empresa?->locale ?: 'pt_BR';
        [$text, $media] = $this->contentOf($message, $locale, $channel->empresa?->country ?? 'BR');
        if ($text === null && $media === null) {
            return; // nothing a person wrote (e.g. a key distribution message)
        }

        $this->inbound->store(
            $channel,
            $contact,
            $text ?? __("messages.inbound_media_{$media}", [], $locale),
            isset($info['ID']) ? (string) $info['ID'] : null,
            isset($info['PushName']) && $info['PushName'] !== '' ? mb_substr((string) $info['PushName'], 0, 255) : null,
            in_array($media, ['audio', 'voice'], true) ? $this->voiceNote($message, $payload) : null,
        );
    }

    /**
     * Typed on the linked phone (or WhatsApp Web): the chat is with the recipient, so the contact
     * is the chat's number, not the sender (that is the channel's own).
     *
     * @param array<string, mixed> $info
     * @param array<string, mixed> $message
     */
    private function sentFromPhone(WhatsAppChannel $channel, array $info, array $message): void
    {
        $contact = $this->contactOf(['Chat' => $info['Chat'] ?? '', 'Sender' => $info['RecipientAlt'] ?? '']);
        if ($contact === null) {
            return;
        }

        $locale = $channel->empresa?->locale ?: 'pt_BR';
        [$text, $media] = $this->contentOf($message, $locale, $channel->empresa?->country ?? 'BR');
        if ($text === null && $media === null) {
            return;
        }

        app(PhoneSentMessage::class)->record(
            $channel,
            $contact,
            $text ?? __("messages.inbound_media_{$media}", [], $locale),
            isset($info['ID']) ? (string) $info['ID'] : null,
        );
    }

    /**
     * The audio to transcribe. WuzAPI downloads it and sends it as base64 (unless run with
     * -skipmedia); without it, or when too long, the note is stored unheard.
     *
     * @param array<string, mixed> $message
     * @param array<string, mixed> $payload
     * @return array{base64: ?string, mime: string, seconds: int}
     */
    private function voiceNote(array $message, array $payload): array
    {
        $seconds = (int) ($message['audioMessage']['seconds'] ?? 0);
        $base64 = $payload['base64'] ?? null;
        $usable = is_string($base64) && $base64 !== ''
            && $seconds <= (int) config('transcription.max_seconds')
            && strlen($base64) <= (int) config('transcription.max_bytes') * 4 / 3 + 4;

        return [
            'base64'  => $usable ? $base64 : null,
            'mime'    => (string) ($payload['mimeType'] ?? $message['audioMessage']['mimetype'] ?? 'audio/ogg'),
            'seconds' => $seconds,
        ];
    }

    /**
     * Inbound typing/recording presence from WuzAPI (whatsmeow events.ChatPresence).
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $payload
     */
    private function chatPresence(WhatsAppChannel $channel, array $event, array $payload): void
    {
        $source = is_array($event['MessageSource'] ?? null) ? $event['MessageSource'] : $event;
        if (!empty($source['IsFromMe']) || !empty($source['IsGroup'])) {
            return;
        }

        $contact = $this->contactOf($source);
        if ($contact === null) {
            return;
        }

        $state = strtolower(trim((string) ($event['State'] ?? $payload['state'] ?? '')));
        if ($state === 'composing') {
            $this->typing->markTyping($channel, $contact, true);
        } elseif ($state === 'paused') {
            $this->typing->markTyping($channel, $contact, false);
        }
    }

    /**
     * Delivered/Read of messages we sent, by the id we gave them. "ReadSelf" (we read theirs) is not ours.
     *
     * @param array<string, mixed> $event
     */
    private function receipt(WhatsAppChannel $channel, string $state, array $event): void
    {
        $status = ['Delivered' => 'delivered', 'Read' => 'read'][$state] ?? null;
        $ids = array_filter(array_map('strval', (array) ($event['MessageIDs'] ?? [])));
        if (!$status || $ids === []) {
            return;
        }

        Message::whereIn('provider_message_id', $ids)
            ->whereHas('conversation', fn ($q) => $q->where('empresa_id', $channel->empresa_id))
            ->get()
            ->each(function (Message $message) use ($status) {
                if ($message->advanceStatus($status)) {
                    broadcast(new MessageStatusUpdated($message));
                }
            });
    }

    /** The instance's state is read again; if WuzAPI can't answer, what the event says is kept. */
    private function linkChanged(WhatsAppChannel $channel, ?string $reason): void
    {
        try {
            $this->linker->refresh($channel, $reason);
        } catch (WuzapiException $e) {
            Log::warning('WuzAPI instance not read after a link event', ['whatsapp_channel_id' => $channel->id, 'code' => $e->errorCode]);

            if ($reason !== null) {
                $this->linker->apply($channel, ['connected' => false, 'loggedIn' => false, 'qrCodeUrl' => null, 'phone' => null], $reason);
            }
        }
    }

    /**
     * The contact's number; a hidden number ("lid:<digits>") only when WhatsApp gave no phone.
     * Broadcasts, channels and groups are not contacts.
     *
     * @param array<string, mixed> $info
     */
    private function contactOf(array $info): ?string
    {
        $chat = (string) ($info['Chat'] ?? '');
        if ($chat !== '' && !str_ends_with($chat, '@s.whatsapp.net') && !str_ends_with($chat, '@lid')) {
            return null;
        }

        $jids = array_values(array_filter(array_map('strval', [$info['Sender'] ?? '', $info['SenderAlt'] ?? '', $chat])));

        foreach ($jids as $jid) {
            if ($phone = WuzapiProvider::phoneOf($jid)) {
                return $phone;
            }
        }

        foreach ($jids as $jid) {
            if (str_ends_with($jid, '@lid')) {
                $user = explode(':', strstr($jid, '@', true))[0];
                if (ctype_digit($user)) {
                    return "lid:{$user}";
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $message
     * @return array{?string, ?string} the text (or caption) and the media kind
     */
    private function contentOf(array $message, string $locale, string $region): array
    {
        // A shared contact is shown with its name and phones: the chat reads it, and so does the
        // referral check (ReferralService) when a company passes on the owner's contact.
        if ($cards = $this->contactCards($message, $locale, $region)) {
            return [$cards, 'contact'];
        }

        $text = $message['conversation'] ?? $message['extendedTextMessage']['text'] ?? null;
        foreach (self::INTERACTIVE_TEXT as $path) {
            $text ??= is_string($found = data_get($message, $path)) && $found !== '' ? $found : null;
        }
        $media = null;

        foreach (self::MEDIA as $part => $kind) {
            if (isset($message[$part]) && is_array($message[$part])) {
                $media = $kind === 'audio' && !empty($message[$part]['PTT'] ?? $message[$part]['ptt'] ?? false) ? 'voice' : $kind;
                $text ??= $message[$part]['caption'] ?? null;
                break;
            }
        }

        $text = trim((string) $text);

        return [$text !== '' ? $text : null, $media];
    }

    /**
     * "Cartão de contato: Carla Souza — (47) 99691-8841", one line per card; null when there is none.
     *
     * @param array<string, mixed> $message
     */
    private function contactCards(array $message, string $locale, string $region): ?string
    {
        $cards = isset($message['contactMessage']) ? [$message['contactMessage']] : ($message['contactsArrayMessage']['contacts'] ?? []);

        $lines = [];
        foreach (is_array($cards) ? $cards : [] as $card) {
            if (!is_array($card)) {
                continue;
            }

            $parsed = VCard::parse((string) ($card['vcard'] ?? ''));
            $nome = $parsed['nome'] ?? (trim((string) ($card['displayName'] ?? '')) ?: null);
            $lines[] = VCard::line($nome, $parsed['telefones'], $region, $locale);
        }

        $lines = array_filter($lines);

        return $lines ? implode("\n", $lines) : null;
    }
}
