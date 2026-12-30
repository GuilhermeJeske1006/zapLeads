<?php

namespace App\Services\Prospecting;

use Illuminate\Support\Str;

/**
 * Rules an AI-written prospect message must pass before it reaches the review queue: short, no
 * links, at most one emoji, none of the worn-out phrases, no shouting, a question to answer, and no
 * number the model wasn't given (an invented "30% more clients" is a lie told in the user's name).
 */
final class OutreachMessageValidator
{
    public const MAX_LENGTH = 300;

    /** Lowercase and without accents, as normalize() leaves the text. */
    private const FORBIDDEN = [
        'espero que esteja bem', 'espero que voce esteja bem', 'meu nome e', 'gostaria de apresentar',
        'solucao inovadora', 'parceria',
        'espero que estes bien', 'mi nombre es', 'me gustaria presentar', 'solucion innovadora',
    ];

    private const LINK = '/(https?:\/\/|www\.|wa\.me|\b[a-z0-9-]+\.(com|net|org|io|app|me|br|ar|ly|co|info|store|online|site|shop|biz|page|link|xyz|dev|ai|gg)\b)/iu';

    private const EMOJI = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}]/u';

    /** A run of 4+ capital letters, like "GRÁTIS" or "PROMOÇÃO". */
    private const CAPS = '/\b\p{Lu}{4,}\b/u';

    private const NUMBER = '/\d+(?:[.,]\d+)?/u';

    /**
     * Short codes for what breaks the rules (e.g. "too_long", "number:30"); empty when it passes.
     *
     * @param  string  $sources  everything the model was given: the facts it may quote
     * @return list<string>
     */
    public static function violations(string $message, string $sources, bool $needsQuestion = true, array $allowedHosts = []): array
    {
        $violations = [];

        if (mb_strlen($message) > self::MAX_LENGTH) {
            $violations[] = 'too_long';
        }

        // A link to one of the empresa's own addresses (agenda, support, docs) is allowed in a reply;
        // the rest of the rules read the text without it.
        $message = self::withoutAllowedLinks($message, $allowedHosts);
        $normalized = self::normalize($message);

        if (preg_match(self::LINK, $message)) {
            $violations[] = 'link';
        }

        // Counted as the reader sees them: a flag or a family is several code points and one emoji.
        preg_match_all('/\X/u', $message, $characters);
        if (count(preg_grep(self::EMOJI, $characters[0])) > 1) {
            $violations[] = 'emojis';
        }

        foreach (self::FORBIDDEN as $phrase) {
            if (preg_match('/\b' . preg_quote($phrase, '/') . '\b/u', $normalized)) {
                $violations[] = "phrase:{$phrase}";
            }
        }

        // Names in the data may be written in capitals ("CNPJ", "STUDIO BELLA"): those are allowed.
        preg_match_all(self::CAPS, $message, $caps);
        if (array_filter($caps[0], fn (string $word) => !str_contains($sources, $word))) {
            $violations[] = 'caps';
        }

        $known = self::numbers($sources);
        $known = [...$known, ...self::totals($message, $known)];
        foreach (array_unique(self::numbers($message)) as $number) {
            if (!in_array($number, $known, true)) {
                $violations[] = "number:{$number}";
            }
        }

        if ($needsQuestion && !str_contains($message, '?')) {
            $violations[] = 'no_question';
        } elseif ($needsQuestion) {
            // A greeting like "Oi! Tudo bem?" is not a second sales question.
            $body = preg_replace('/^\s*(?:(?:oi|olá|bom dia|boa tarde|boa noite)[!,.\s]+)?tudo (?:bem|certo|bom)\?\s*/iu', '', $message);
            if (preg_match('/\?[^?]+\?/u', $body)) {
                $violations[] = 'multiple_questions';
            }
        }

        return $violations;
    }

    /**
     * Domains as the user types them ("agenda.veddi.com.br", "https://veddi.com.br/ajuda"), reduced
     * to lowercase hosts without "www.". Invalid entries are dropped.
     *
     * @return list<string>
     */
    public static function hosts(array|string|null $entries): array
    {
        $entries = is_array($entries) ? $entries : (preg_split('/[\s,]+/', (string) $entries) ?: []);
        $hosts = [];
        foreach ($entries as $entry) {
            $entry = trim(mb_strtolower((string) $entry));
            if ($entry === '') {
                continue;
            }
            $host = parse_url(str_contains($entry, '://') ? $entry : "https://{$entry}", PHP_URL_HOST);
            $host = is_string($host) ? preg_replace('/^www\./', '', $host) : null;
            if ($host && preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host)) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    /** Removes links whose host is one of $hosts or below one of them. */
    private static function withoutAllowedLinks(string $message, array $hosts): string
    {
        if ($hosts === []) {
            return $message;
        }

        return preg_replace_callback('/(?:https?:\/\/)?(?:www\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:\/[^\s]*)?/iu', function (array $m) use ($hosts) {
            $url = rtrim($m[0], '.,;:!?)');
            $host = parse_url(preg_match('/^https?:\/\//i', $url) ? $url : "https://{$url}", PHP_URL_HOST);
            $host = is_string($host) ? preg_replace('/^www\./', '', mb_strtolower($host)) : '';
            foreach ($hosts as $allowed) {
                if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                    return mb_substr($m[0], mb_strlen($url));
                }
            }

            return $m[0];
        }, $message) ?? $message;
    }

    /** "4,8" and "4.8" are the same number. @return list<string> */
    private static function numbers(string $text): array
    {
        preg_match_all(self::NUMBER, $text, $matches);

        return array_map(fn (string $n) => str_replace(',', '.', $n), $matches[0]);
    }

    /**
     * "R$99 + R$99, total R$198": a total that checks out against the known amounts written before
     * it is not an invented number.
     *
     * @param  list<string>  $known
     * @return list<string>
     */
    private static function totals(string $message, array $known): array
    {
        preg_match_all('/R\$\s?(\d{1,3}(?:\.\d{3})+|\d+)(,\d{2})?/u', $message, $amounts, PREG_SET_ORDER);

        $totals = [];
        $sum = $parts = 0;
        foreach ($amounts as $amount) {
            $written = self::numbers($amount[1] . ($amount[2] ?? ''));
            $value = (float) (str_replace('.', '', $amount[1]) . str_replace(',', '.', $amount[2] ?? ''));
            if (array_diff($written, $known) === []) {
                $sum += $value;
                $parts++;
            } elseif ($parts > 1 && abs($value - $sum) < 0.01) {
                array_push($totals, ...$written);
            }
        }

        return $totals;
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(Str::ascii($text));
    }
}
