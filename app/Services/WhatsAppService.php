<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\MessageLog;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WhatsAppCloudProvider;
use App\Services\WhatsApp\WuzapiException;
use App\Support\Phone;
use Closure;
use Illuminate\Support\Facades\Log;
use Twilio\Rest\Client;

class WhatsAppService
{
    /** Wait this long before retrying a transient failure (server down, connection lost). */
    public const RETRY_AFTER_DEFAULT = 60;

    private ?WhatsAppProvider $provider = null;

    private ?Client $client = null;

    /**
     * @param ?Message $outbound the row being sent: it gets the WhatsApp message id before the send,
     *                           so receipts find it and a retry reuses the same id
     */
    public function sendTextMessage(string $phone, string $message, ?int $empresaId = null, ?WhatsAppChannel $channel = null, ?Message $outbound = null): array
    {
        return $this->deliver($phone, $empresaId, $channel, $outbound, 'text', $message,
            fn (WhatsAppChannel $from, string $to, string $id) => $this->providerFor($from)->sendText($from, $to, $message, $id));
    }

    public function sendImageMessage(string $phone, string $imageUrl, string $caption = '', ?int $empresaId = null, ?WhatsAppChannel $channel = null, ?Message $outbound = null): array
    {
        return $this->deliver($phone, $empresaId, $channel, $outbound, 'image', $caption,
            fn (WhatsAppChannel $from, string $to, string $id) => $this->providerFor($from)->sendMedia($from, $to, 'image', $imageUrl, $caption, $id));
    }

    /**
     * "digitando…" for the contact. Only cosmetic, so it never throws.
     *
     * @return bool whether the contact can see it
     */
    public function typing(string $phone, ?int $empresaId, ?WhatsAppChannel $channel, bool $on = true): bool
    {
        if ($channel?->isManual()) {
            return false;
        }
        $channel = $this->resolveChannel($channel, $empresaId);
        $to = $channel?->canSend() ? $this->dialable($phone, $channel) : null;
        if ($to === null) {
            return false;
        }

        try {
            return $this->providerFor($channel)->typing($channel, $to, $on);
        } catch (\Throwable $e) {
            Log::debug('WhatsApp typing indicator failed', ['whatsapp_channel_id' => $channel->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Twilio Content templates. A linked device has no templates and no 24h session to open
     * with one, so nothing is sent. Goes away with the rest of the Twilio code.
     *
     * @param array<string, string> $variables
     */
    public function sendContentTemplate(string $phone, string $contentSid, array $variables, ?int $empresaId = null, ?WhatsAppChannel $channel = null, ?Message $outbound = null): array
    {
        Log::warning('Template send skipped: a linked device has no templates', ['content_sid' => $contentSid, 'empresa_id' => $empresaId, 'message_id' => $outbound?->id]);

        return ['success' => false, 'error' => 'templates_not_supported'];
    }

    /**
     * The template as Twilio has it, with Meta's approval mapped to pending|approved|rejected.
     *
     * @return array{nome: string, idioma: ?string, categoria: ?string, corpo: ?string, variaveis: list<string>, status: string}
     * @throws \Twilio\Exceptions\TwilioException when the template doesn't exist in the account
     */
    public function fetchContentTemplate(string $contentSid): array
    {
        $contents = $this->client()->content->v1->contents($contentSid);
        $content = $contents->fetch();

        try {
            $whatsapp = (array) ($contents->approvalFetch()->fetch()->whatsapp ?? []);
        } catch (\Twilio\Exceptions\RestException) {
            $whatsapp = []; // never submitted to Meta
        }

        $body = null;
        foreach ((array) $content->types as $type) {
            if (is_array($type) && isset($type['body'])) {
                $body = (string) $type['body'];
                break;
            }
        }

        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', (string) $body, $placeholders);
        $variables = array_values(array_unique(array_map('strval', [
            ...array_keys((array) $content->variables),
            ...$placeholders[1],
        ])));
        sort($variables, SORT_NATURAL);

        return [
            'nome'      => (string) ($content->friendlyName ?: $contentSid),
            'idioma'    => $content->language,
            'categoria' => isset($whatsapp['category']) ? strtolower((string) $whatsapp['category']) : null,
            'corpo'     => $body,
            'variaveis' => $variables,
            'status'    => match ($whatsapp['status'] ?? null) {
                'approved'                       => 'approved',
                'rejected', 'disabled', 'paused' => 'rejected', // none of these can be sent
                default                          => 'pending',
            },
        ];
    }

    /** Our message status for the provider's: anything not yet accepted by WhatsApp is still "sending". */
    public static function localStatus(?string $providerStatus): string
    {
        return match ($providerStatus) {
            'sent', 'delivered', 'read', 'failed' => $providerStatus,
            default                               => 'sending',
        };
    }

    /**
     * The WhatsApp id of a message: derived from our row, so a retry sends the same id (WhatsApp
     * keeps one message per id) and receipts find the row; random when there is no row.
     */
    public static function messageIdFor(?Message $outbound): string
    {
        $hex = $outbound?->id
            ? hash_hmac('sha256', "msg-{$outbound->id}", (string) config('app.key'))
            : bin2hex(random_bytes(9));

        return '3EB0' . strtoupper(substr($hex, 0, 18));
    }

    /**
     * Every send: the empresa's linked channel, a dialable contact, opt-out, and the message id
     * receipts come back with.
     *
     * @param Closure(WhatsAppChannel, string, string): array $send
     * @return array{success: true, data: array{id: string, status: string}}|array{success: false, error: string, code?: ?string, retry_after?: ?int, ambiguous?: bool}
     */
    private function deliver(string $phone, ?int $empresaId, ?WhatsAppChannel $channel, ?Message $outbound, string $tipo, string $logText, Closure $send): array
    {
        $scopeId = $outbound?->conversation?->channel_scope_id;
        if ($channel?->isManual() && (!$outbound || $outbound->origem !== Message::ORIGEM_PAINEL
            || $outbound->sender !== 'user' || $outbound->ai_generated || $outbound->automation_purpose
            || $outbound->outreach_draft_id || $scopeId !== (int) $channel->id)) {
            return ['success' => false, 'code' => 'manual_channel', 'error' => 'manual_channel'];
        }
        if ($scopeId && ((int) $channel?->id !== $scopeId || !$channel->canSend() || $channel->isUnlinked())) {
            return ['success' => false, 'code' => 'assigned_channel_unavailable', 'error' => __('messages.whatsapp_assigned_channel_unavailable')];
        }

        $channel = $this->resolveChannel($channel, $empresaId);
        if (!$channel) {
            return ['success' => false, 'error' => 'no_channel'];
        }

        if (!$channel->canSend()) {
            Log::warning('WhatsApp send skipped: channel without WuzAPI instance', ['whatsapp_channel_id' => $channel->id, 'provider' => $channel->provider]);
            return ['success' => false, 'error' => 'channel_not_linked'];
        }

        $empresaId = (int) $channel->empresa_id;

        $to = $this->dialable($phone, $channel);
        if ($to === null) {
            return ['success' => false, 'error' => 'invalid_phone'];
        }

        if ($this->isOptedOut($to, $empresaId)) {
            Log::info('Opted-out lead, skipping send', ['phone' => $to, 'empresa_id' => $empresaId]);
            return ['success' => false, 'error' => 'opted_out'];
        }

        if ($outbound && ($reason = app(\App\Services\Prospecting\OutboundMessagePolicy::class)->reason($outbound, $empresaId, $to))) {
            return ['success' => false, 'error' => $reason, 'code' => $reason];
        }

        $messageId = self::messageIdFor($outbound);
        // The number it actually leaves through (an unusable one falls back to the default).
        if ($outbound && ($outbound->provider_message_id !== $messageId || (int) $outbound->whatsapp_channel_id !== (int) $channel->id)) {
            $outbound->update(['provider_message_id' => $messageId, 'whatsapp_channel_id' => $channel->id]);
        }

        try {
            Log::debug('WhatsApp send', [
                'tipo'                => $tipo,
                'to'                  => $to,
                'empresa_id'          => $empresaId,
                'whatsapp_channel_id' => $channel->id,
                'message_id'          => $outbound?->id,
            ]);

            $sent = $send($channel, $to, $messageId);
            $result = ['id' => (string) ($sent['id'] ?? $messageId), 'status' => (string) ($sent['status'] ?? 'sent')];

            $this->log($empresaId, $to, $logText, $tipo, 'outbound', 'success', $result);

            return ['success' => true, 'data' => $result];
        } catch (\Throwable $e) {
            $code = $e instanceof WuzapiException ? $e->errorCode : null;
            // Refused before sending (bad input, a call that never left): a definite failure. Anything
            // else may have reached WhatsApp: "unknown", never sent again on its own.
            $ambiguous = $e instanceof WuzapiException ? $e->isAmbiguous() : !$e instanceof \InvalidArgumentException;
            $retryAfter = $e instanceof WuzapiException && $e->isTransient() && !$ambiguous
                ? max(1, $e->retryAfter ?? self::RETRY_AFTER_DEFAULT) : null;

            // WhatsApp is holding this number back: more first messages would turn it into a ban.
            if (in_array($code, ChannelHealthService::SERVER_BLOCKS, true)) {
                rescue(fn () => app(ChannelHealthService::class)->pause($channel, $code));
            }

            Log::error('WhatsApp send failed', ['tipo' => $tipo, 'phone' => $to, 'code' => $code, 'error' => $e->getMessage()]);
            $this->log($empresaId, $to, $logText, $tipo, 'outbound', 'failed', ['error' => $e->getMessage(), 'code' => $code]);

            return ['success' => false, 'error' => $e->getMessage(), 'code' => $code, 'retry_after' => $retryAfter, 'ambiguous' => $ambiguous];
        }
    }

    private function provider(): WhatsAppProvider
    {
        return $this->provider ??= app(WhatsAppProvider::class);
    }

    /** The adapter that holds $channel's credentials: a channel's token only goes to its own server. */
    public function providerFor(WhatsAppChannel $channel): WhatsAppProvider
    {
        if ($channel->provider === WhatsAppChannel::PROVIDER_CLOUD) {
            return app(WhatsAppCloudProvider::class);
        }

        return $this->provider();
    }

    /** Legacy Twilio client, only for template sync until templates go. */
    private function client(): Client
    {
        return $this->client ??= new Client(config('twilio.sid'), config('twilio.token'));
    }

    /**
     * Tenant messages always leave through one of the empresa's own channels. There is no
     * platform-wide fallback sender: a lead must never hear from another tenant's number.
     * A conversation still on a channel that can't send (a legacy Twilio number, an inactive
     * one) moves to the empresa's default channel.
     */
    private function resolveChannel(?WhatsAppChannel $channel, ?int $empresaId): ?WhatsAppChannel
    {
        if ($channel && $empresaId && (int) $channel->empresa_id !== $empresaId) {
            Log::warning('WhatsApp send skipped: channel belongs to another empresa', [
                'empresa_id' => $empresaId,
                'whatsapp_channel_id' => $channel->id,
            ]);
            return null;
        }

        if (!$channel?->canSend()) {
            $empresa = $channel?->empresa ?? ($empresaId ? Empresa::find($empresaId) : null);
            $channel = $empresa?->defaultChannel() ?? $channel;
        }

        if (!$channel) {
            Log::warning('WhatsApp send skipped: no active channel', ['empresa_id' => $empresaId]);
            return null;
        }

        return $channel;
    }

    /** E.164 read with the empresa's country, or a hidden-number id kept as is; null when it can't be dialed. */
    private function dialable(string $phone, WhatsAppChannel $channel): ?string
    {
        if (Phone::isLid($phone)) {
            // Only the API that handed out the id can write to it: on the other one a LID's digits
            // would read as a stranger's phone. A business-scoped user id is case-sensitive.
            $bsuid = str_starts_with($phone, 'bsuid:');
            if ($channel->provider !== ($bsuid ? WhatsAppChannel::PROVIDER_CLOUD : WhatsAppChannel::PROVIDER_WUZAPI)) {
                return null;
            }

            return $bsuid ? $phone : strtolower(trim($phone));
        }

        $e164 = Phone::canonical($phone, $channel->empresa?->country ?? 'BR');

        if ($e164 === null) {
            Log::warning('WhatsApp send skipped: invalid phone', ['phone' => $phone, 'empresa_id' => $channel->empresa_id]);
        }

        return $e164;
    }

    private function isOptedOut(string $e164, int $empresaId): bool
    {
        return Lead::query()
            ->where('empresa_id', $empresaId)
            ->where('telefone_e164', $e164)
            ->whereNotNull('opted_out_at')
            ->exists();
    }

    private function log(?int $empresaId, string $phone, string $message, string $tipo, string $direcao, string $status, ?array $response = null): void
    {
        if (!$empresaId) {
            Log::warning('Skipping MessageLog insert: missing empresa_id', ['phone' => $phone]);
            return;
        }

        MessageLog::create([
            'empresa_id'        => $empresaId,
            'telefone'          => $phone,
            'mensagem'          => $message,
            'tipo'              => $tipo,
            'direcao'           => $direcao,
            'status'            => $status,
            'provider_response' => $response,
        ]);
    }
}
