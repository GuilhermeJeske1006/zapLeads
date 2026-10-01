<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/** A refused or unreachable wuapi call. Branch on errorCode (the API's "code"), never on the message. */
class WuapiException extends RuntimeException
{
    /** Retrying the same request (same Idempotency-Key) may work. */
    private const TRANSIENT = ['rate_limited', 'internal_error', 'whatsapp_error', 'engine_unavailable', 'connection_failed'];

    /** @param array<string, mixed> $details */
    public function __construct(
        string $message,
        public readonly ?string $errorCode = null,
        public readonly ?int $status = null,
        public readonly ?int $retryAfter = null,
        public readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
    }

    public static function fromResponse(Response $response): self
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $retryAfter = $response->header('Retry-After');

        return new self(
            (string) ($body['message'] ?? "wuapi answered {$response->status()}"),
            isset($body['code']) ? (string) $body['code'] : null,
            $response->status(),
            is_numeric($retryAfter) ? max(1, (int) $retryAfter) : null,
            is_array($body['details'] ?? null) ? $body['details'] : [],
        );
    }

    public static function connection(ConnectionException $e): self
    {
        return new self('wuapi unreachable: ' . $e->getMessage(), 'connection_failed', previous: $e);
    }

    public static function notConfigured(): self
    {
        return new self('WUAPI_API_KEY is not set', 'not_configured');
    }

    public function isTransient(): bool
    {
        return in_array($this->errorCode, self::TRANSIENT, true);
    }
}
