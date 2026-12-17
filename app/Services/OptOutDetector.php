<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Whether an inbound message asks to stop receiving messages. Terms match whole words only, so
 * "pare" doesn't match "parece" nor "parar" match "preparar". A bare command ("Sair", "pode parar")
 * is enough; in a longer message the term may mean something else ("não quero perder essa
 * promoção"), so the fast model decides. When it can't, the request is honoured: messaging
 * someone who asked to stop is the worse mistake.
 */
class OptOutDetector
{
    /** No more offers: prospecting and campaigns end; a meeting already booked stays. */
    public const STOP_MARKETING = 'stop_marketing';

    /** No more messages at all. */
    public const STOP_ALL = 'stop_all';

    /** Refusals of the offer, not of every message. */
    private const MARKETING_TERMS = ['nao quero', 'nao tenho interesse', 'no me interesa', 'no quiero'];

    private const STOP_TERMS = [
        'sair', 'parar', 'pare', 'parem', 'stop', 'cancelar', 'remover', 'remova', 'remove', 'removam',
        'descadastrar', 'descadastre', 'descadastra', 'nao me mande',
        'nao me mandem', 'nao mande mais', 'nao mandem mais', 'nao envie mais', 'nao enviem mais',
        'para de mandar', 'para de enviar', 'para de me', 'tira da lista', 'me tira dessa lista', 'me tire da lista',
        // Spanish ("es" is a supported locale)
        'deja de', 'dejen de', 'dar de baja', 'darme de baja', 'baja',
        'no me escriban', 'no me escribas', 'no me envien', 'no envien mas',
    ];

    private const TERMS = [...self::STOP_TERMS, ...self::MARKETING_TERMS];

    /** Up to this many words, a message with a term is the command itself. */
    private const COMMAND_WORDS = 2;

    /** What a customer cancels or removes without asking to stop the messages ("cancelar assinatura"). */
    private const OBJECTS = [
        'assinatura', 'plano', 'modulo', 'pedido', 'compra', 'reserva', 'agendamento', 'horario',
        'reuniao', 'consulta', 'item', 'produto', 'suscripcion', 'cita', 'reunion',
    ];

    public function __construct(
        private readonly AIService $ai,
    ) {}

    public function isOptOut(string $text): bool
    {
        return $this->kind($text) !== null;
    }

    /** STOP_ALL, STOP_MARKETING, or null when $text doesn't ask to stop. */
    public function kind(string $text): ?string
    {
        $normalized = self::normalize($text);

        if (!self::has($normalized, self::TERMS)) {
            return null;
        }

        $kind = self::has($normalized, self::STOP_TERMS) ? self::STOP_ALL : self::STOP_MARKETING;

        $words = explode(' ', $normalized);
        if (count($words) <= self::COMMAND_WORDS && !array_intersect($words, self::OBJECTS)) {
            return $kind;
        }

        return ($this->ai->classificarRespostaProspeccao($text) ?? 'opt_out') === 'opt_out' ? $kind : null;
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
