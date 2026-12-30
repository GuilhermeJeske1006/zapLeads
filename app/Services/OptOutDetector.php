<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Whether an inbound message asks to stop receiving messages. Terms match whole words only, so
 * "pare" doesn't match "parece" nor "parar" match "preparar". A bare command ("Sair", "pode parar")
 * is enough; with any word that isn't a filler the term may mean something else ("vou sair", "não quero perder
 * essa promoção"), so the fast model decides. When it can't, the request is honoured: messaging
 * someone who asked to stop is the worse mistake.
 */
class OptOutDetector
{
    /** No more offers: prospecting and campaigns end; a meeting already booked stays. */
    public const STOP_MARKETING = 'stop_marketing';

    /** No more messages at all. */
    public const STOP_ALL = 'stop_all';

    /** Refusals of the offer, not of every message. */
    private const MARKETING_TERMS = [
        'nao quero', 'nao tenho interesse', 'no me interesa', 'no quiero',
    ];

    private const STOP_TERMS = [
        'sair', 'parar', 'pare', 'parem', 'stop', 'cancelar', 'remover', 'remova', 'remove', 'removam',
        'descadastrar', 'descadastre', 'descadastra', 'nao me mande',
        'nao me mandem', 'nao mande mais', 'nao mandem mais', 'nao envie mais', 'nao enviem mais',
        // Typed in a hurry: "para de manda msg", "n manda mais mensagem", "não me envia", "chega de msg".
        '(?:para|pare|parem) (?:de (?:me )?(?:manda[a-z]*|envia[a-z]*|mensagem|msgs?)|com (?:isso|essas? (?:mensagem|mensagens|msgs?)))',
        'chega de (?:mensagem|mensagens|msgs?)',
        '(?:nao|n) me (?:manda|mande|mandem|envia|envie|enviem)',
        '(?:nao|n) (?:manda|mande|mandem|mandar|envia|envie|enviem|enviar) (?:mais (?:nada|mensagem|mensagens|msgs?)|(?:mensagem|mensagens|msgs?))',
        'n (?:manda|mande|envia|envie) mais',
        'para de me', 'tira da lista', 'me tira dessa lista', 'me tire da lista',
        'nao manda mais', 'nao mandar mais', 'nao me manda mais', 'nao envia mais', 'nao me chama mais', 'nao me chame mais',
        'me exclui', 'me exclua', 'exclui meu numero', 'exclua meu numero', 'apaga meu numero', 'apague meu numero',
        'tira meu numero', 'tire meu numero',
        // Spanish ("es" is a supported locale)
        'deja de', 'dejen de', 'dar de baja', 'darme de baja', 'baja',
        'no me escriban', 'no me escribas', 'no me envien', 'no envien mas',
    ];

    private const TERMS = [...self::STOP_TERMS, ...self::MARKETING_TERMS];

    /** Up to this many words, a message with a term may be the command itself. */
    private const COMMAND_WORDS = 2;

    /** Words that keep a command a command ("pode parar", "sair por favor"). Any other one may change what it means. */
    private const FILLERS = [
        'por', 'favor', 'pf', 'pfv', 'pfvr', 'plz', 'please', 'porfa', 'pode', 'podem', 'quero', 'me', 'agora', 'tudo',
        'obrigado', 'obrigada', 'obg', 'valeu', 'gracias',
    ];

    public function __construct(
        private readonly AIService $ai,
    ) {}

    public function isOptOut(string $text): bool
    {
        return $this->kind($text) !== null;
    }

    /** STOP_ALL, STOP_MARKETING, or null when $text doesn't ask to stop. */
    public function kind(string $text, bool $classify = true): ?string
    {
        $normalized = self::normalize($text);

        if (!self::has($normalized, self::TERMS)) {
            return null;
        }

        $kind = self::has($normalized, self::STOP_TERMS) ? self::STOP_ALL : self::STOP_MARKETING;

        if (self::isCommand($normalized)) {
            return $kind;
        }

        if (!$classify) {
            return null;
        }

        return ($this->ai->classificarRespostaProspeccao($text) ?? 'opt_out') === 'opt_out' ? $kind : null;
    }

    /** Short, and nothing but terms and fillers: there is no sentence to interpret. */
    private static function isCommand(string $normalized): bool
    {
        if (str_word_count($normalized, 0, '0123456789') > self::COMMAND_WORDS) {
            return false;
        }

        $terms = self::TERMS;
        usort($terms, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $rest = preg_split('/ +/', (string) preg_replace('/\b(' . implode('|', $terms) . ')\b/', ' ', $normalized), -1, PREG_SPLIT_NO_EMPTY);

        return array_diff($rest, self::FILLERS) === [];
    }

    /** @param list<string> $terms */
    private static function has(string $normalized, array $terms): bool
    {
        return (bool) preg_match('/\b(' . implode('|', $terms) . ')\b/', $normalized);
    }

    /** Lowercase, no accents or punctuation, single spaces. */
    private static function normalize(string $text): string
    {
        $text = (string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text)));

        return trim($text);
    }
}
