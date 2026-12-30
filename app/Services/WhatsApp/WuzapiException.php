<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A refused or unreachable WuzAPI call. WuzAPI answers errors as {code, error, success: false}
 * with a free-text error: errorCode is our reading of it.
 */
class WuzapiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly ?int $status = null,
        ?\Throwable $previous = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
    }

    public static function fromResponse(Response $response): self
    {
        $body = $response->json();
        $error = is_array($body) ? (string) ($body['error'] ?? $body['message'] ?? '') : '';
        $text = strtolower($error);
        // WhatsApp's own refusal, passed through: "error sending message: server returned error 463".
        preg_match('/server returned error (\d+)/', $text, $server);

        $code = match (true) {
            ($server[1] ?? null) === '463'                                    => 'reachout_timelock',
            ($server[1] ?? null) === '475'                                    => 'message_capped',
            isset($server[1])                                                 => 'server_rejected',
            $response->status() === 401                                       => 'unauthorized',
            $response->status() === 404                                       => 'not_found',
            $response->status() === 429                                       => 'rate_limited',
            str_contains($text, 'already connected')                          => 'already_connected',
            str_contains($text, 'already logged in')                          => 'already_linked',
            str_contains($text, 'no session'), str_contains($text, 'not connected'),
            str_contains($text, 'not logged')                                 => 'account_not_ready',
            in_array($response->status(), [502, 503, 504], true)              => 'server_unavailable',
            default                                                           => 'request_failed',
        };

        $retryAfter = $response->header('Retry-After');

        return new self(
            $error !== '' ? $error : "WuzAPI answered {$response->status()}", $code, $response->status(),
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }

    public static function connection(ConnectionException $e, string $label = 'WuzAPI'): self
    {
        return new self("{$label} unreachable: " . $e->getMessage(),
            self::isConnectPhase($e) ? 'connection_refused' : 'connection_failed', previous: $e);
    }

    /**
     * The request never reached the server (DNS, refused, connect timeout): repeating it is safe.
     * Anything else (a read timeout, a dropped answer) may have been carried out.
     */
    public static function isConnectPhase(\Throwable $e): bool
    {
        return (bool) preg_match('/cURL error (6|7)\b|Could not resolve|Failed to connect|Connection refused|Connection timed out after|Resolving timed out/i', $e->getMessage());
    }

    public static function notConfigured(string $what): self
    {
        return new self("{$what} is not set", 'not_configured');
    }

    /** Retrying the same call later may work. */
    public function isTransient(): bool
    {
        return in_array($this->errorCode, ['connection_refused', 'connection_failed', 'server_unavailable', 'rate_limited'], true);
    }

    /**
     * The call may have been carried out though no answer says so: a send must not be repeated.
     * A server error that names its reason ("no session") is a refusal, not a doubt.
     */
    public function isAmbiguous(): bool
    {
        return $this->errorCode === 'connection_failed'
            || (in_array($this->status, [500, 502, 504], true)
                && in_array($this->errorCode, ['request_failed', 'server_unavailable', (string) $this->status], true));
    }
}
