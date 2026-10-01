<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\MessageLog;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WuapiException;
use App\Support\Phone;
use Closure;
use Illuminate\Support\Facades\Log;
use Twilio\Rest\Client;

class WhatsAppService
{
    /** Wait this long before retrying a transient failure the API gave no Retry-After for. */
    public const RETRY_AFTER_DEFAULT = 60;

    private ?WhatsAppProvider $provider = null;

    private ?Client $client = null;

    /**
     * @param ?Message $outbound the row being sent: its id makes the send idempotent (Idempotency-Key)
     *                           and comes back in the status webhooks (metadata.message_id)
     */
    public function sendTextMessage(string $phone, string $message, ?int $empresaId = null, ?WhatsAppChannel $channel = null, ?Message $outbound = null): array
    {
        return $this->deliver($phone, $empresaId, $channel, $outbound, 'text', $message,
            fn (string $accountId, string $to, array $metadata, ?string $key) => $this->provider()->sendText($accountId, $to, $message, $metadata, $key));
    }

    public function sendImageMessage(string $phone, string $imageUrl, string $caption = '', ?int $empresaId = null, ?WhatsAppChannel $channel = null, ?Message $outbound = null): array
    {
        return $this->deliver($phone, $empresaId, $channel, $outbound, 'image', $caption,
            fn (string $accountId, string $to, array $metadata, ?string $key) => $this->provider()->sendMedia($accountId, $to, 'image', $imageUrl, $caption, $metadata, $key));
    }

    /**
     * Twilio Content templates. A linked device has no templates and no 24h session to open
     * with one, so nothing is sent. Goes away with the rest of the Twilio code.
     *
     * @param array<string, string> $variables
     */
    public function sendContentTemplate(string $phone, string $contentSid, array $variables, ?int $empresaId = null, ?WhatsAppChannel $channel = null, ?Message $outbound = null): array
    {
        Log::warning('Template send skipped: wuapi has no templates', ['content_sid' => $contentSid, 'empresa_id' => $empresaId, 'message_id' => $outbound?->id]);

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

    public function registerWebhook(string $numero): array
    {
        $phone = preg_replace('/^whatsapp:/i', '', trim($numero));
        if (!str_starts_with($phone, '+')) {
            $phone = '+' . ltrim($phone, '+');
        }

        $webhookUrl = route('webhook.twilio');

        try {
            $numbers = $this->client()->incomingPhoneNumbers->read(['phoneNumber' => $phone]);

            if (empty($numbers)) {
                Log::warning('registerWebhook: number not found in Twilio account', ['numero' => $phone]);
                return ['success' => false, 'error' => "Número {$phone} não encontrado na conta Twilio."];
            }

            $sid = $numbers[0]->sid;

            $this->client()->incomingPhoneNumbers($sid)->update([
                'smsUrl'    => $webhookUrl,
                'smsMethod' => 'POST',
            ]);

            Log::info('registerWebhook: webhook configured', ['numero' => $phone, 'url' => $webhookUrl, 'sid' => $sid]);

            return ['success' => true, 'webhook_url' => $webhookUrl];
        } catch (\Throwable $e) {
            Log::error('registerWebhook failed', ['numero' => $phone, 'error' => $e->getMessage()]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /** Our message status for the provider's: a queued send is still "sending" until the webhook says sent. */
    public static function localStatus(?string $providerStatus): string
    {
        return match ($providerStatus) {
            'sent', 'delivered', 'read', 'failed' => $providerStatus,
            default                               => 'sending',
        };
    }

    /**
     * Every send: the empresa's linked channel, a dialable contact, opt-out, and the message id
     * so retries never send twice and status webhooks find the row.
     *
     * @param Closure(string, string, array<string, string>, ?string): array $send
     * @return array{success: true, data: array{sid: string, status: string}}|array{success: false, error: string, code?: ?string, retry_after?: ?int}
     */
    private function deliver(string $phone, ?int $empresaId, ?WhatsAppChannel $channel, ?Message $outbound, string $tipo, string $logText, Closure $send): array
    {
        $channel = $this->resolveChannel($channel, $empresaId);
        if (!$channel) {
            return ['success' => false, 'error' => 'no_channel'];
        }

        if (!$channel->canSend()) {
            Log::warning('WhatsApp send skipped: channel not linked to wuapi', ['whatsapp_channel_id' => $channel->id, 'provider' => $channel->provider]);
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

        $metadata = ['empresa_id' => (string) $empresaId];
        if ($outbound?->id) {
            $metadata['message_id'] = (string) $outbound->id;
        }
        $idempotencyKey = $outbound?->id ? "msg-{$outbound->id}" : null;

        try {
            Log::debug('WhatsApp send', [
                'tipo'                => $tipo,
                'to'                  => $to,
                'empresa_id'          => $empresaId,
                'whatsapp_channel_id' => $channel->id,
                'message_id'          => $outbound?->id,
            ]);

            $sent = $send($channel->wuapi_account_id, $to, $metadata, $idempotencyKey);
            $result = ['sid' => (string) ($sent['id'] ?? ''), 'status' => (string) ($sent['status'] ?? 'queued')];

            $this->log($empresaId, $to, $logText, $tipo, 'outbound', 'success', $result);

            return ['success' => true, 'data' => $result];
        } catch (\Throwable $e) {
            $code = $e instanceof WuapiException ? $e->errorCode : null;
            $retryAfter = $e instanceof WuapiException && $e->isTransient() ? ($e->retryAfter ?? self::RETRY_AFTER_DEFAULT) : null;

            Log::error('WhatsApp send failed', ['tipo' => $tipo, 'phone' => $to, 'code' => $code, 'error' => $e->getMessage()]);
            $this->log($empresaId, $to, $logText, $tipo, 'outbound', 'failed', ['error' => $e->getMessage(), 'code' => $code]);

            return ['success' => false, 'error' => $e->getMessage(), 'code' => $code, 'retry_after' => $retryAfter];
        }
    }

    private function provider(): WhatsAppProvider
    {
        return $this->provider ??= app(WhatsAppProvider::class);
    }

    /** Legacy Twilio client, only for template sync and number webhooks until those go. */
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
            return strtolower(trim($phone));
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
