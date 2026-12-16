<?php

namespace App\Services\Tools;

/** Redacts credentials, tokens and sensitive fields before persisting or logging tool payloads. */
final class LogRedactor
{
    private const SENSITIVE_KEYS = [
        'authorization',
        'token',
        'access_token',
        'refresh_token',
        'secret',
        'password',
        'senha',
        'api_key',
        'apikey',
        'x-api-key',
        'cookie',
        'set-cookie',
        'credential',
        'credentials',
        'private_key',
        'cpf',
        'credit_card',
        'cvv',
    ];

    private const PII_KEYS = [
        'email',
        'e-mail',
        'telefone',
        'phone',
        'whatsapp',
        'celular',
        'cnpj',
        'rg',
        'endereco',
        'address',
        'cpf',
    ];

    public static function redact(mixed $value, ?int $maxLength = 2000): mixed
    {
        return self::walk($value, redactPii: false, maxLength: $maxLength);
    }

    /** Redacts both secrets/credentials and personal identifiable information (PII) for audit/observability logs. */
    public static function redactPii(mixed $value, ?int $maxLength = 2000): mixed
    {
        return self::walk($value, redactPii: true, maxLength: $maxLength);
    }

    private static function walk(mixed $value, bool $redactPii, ?int $maxLength = 2000): mixed
    {
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && (self::isSensitiveKey($key) || ($redactPii && self::isPiiKey($key)))) {
                    $clean[$key] = '[REDACTED]';
                } else {
                    $clean[$key] = self::walk($item, $redactPii, $maxLength);
                }
            }

            return $clean;
        }

        if (is_string($value)) {
            return self::redactString($value, $redactPii, $maxLength);
        }

        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key));
        foreach (self::SENSITIVE_KEYS as $needle) {
            if ($normalized === $needle || str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function isPiiKey(string $key): bool
    {
        $normalized = strtolower(trim($key));
        foreach (self::PII_KEYS as $needle) {
            if ($normalized === $needle || str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function redactString(string $text, bool $redactPii, ?int $maxLength): string
    {
        $text = (string) preg_replace('/(Bearer\s+)[A-Za-z0-9._~+\/-]+=*/i', '$1[REDACTED]', $text);
        $text = (string) preg_replace('/(Basic\s+)[A-Za-z0-9+\/=]+/i', '$1[REDACTED]', $text);
        $text = (string) preg_replace('/(sk-[A-Za-z0-9_-]{8,})/i', '[REDACTED]', $text);

        if ($redactPii) {
            // Emails
            $text = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[REDACTED_EMAIL]', $text);
            // CPF (000.000.000-00) and CNPJ (00.000.000/0000-00)
            $text = (string) preg_replace('/\b\d{3}\.\d{3}\.\d{3}-\d{2}\b/', '[REDACTED_CPF]', $text);
            $text = (string) preg_replace('/\b\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}\b/', '[REDACTED_CNPJ]', $text);
            // International / BR phone numbers (+55..., (47) 99999-9999, etc.)
            $text = (string) preg_replace('/(?:\+\d{1,3}[\s.-]?)?(?:\(?\d{2,3}\)?[\s.-]?)\d{4,5}[\s.-]?\d{4}\b/', '[REDACTED_PHONE]', $text);
        }

        return $maxLength === null ? $text : mb_substr($text, 0, $maxLength);
    }
}
