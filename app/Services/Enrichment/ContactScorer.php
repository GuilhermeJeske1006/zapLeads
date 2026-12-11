<?php

namespace App\Services\Enrichment;

/**
 * How likely each number is to be the owner's WhatsApp (0-100), by config/enrichment.php:
 *
 *   base of the best source ......... indicação 70, MEI registry 60, wa.me on the site 45, bio page 40,
 *                                     registry 30, Google 25 ...
 *   + mobile line ................... 15
 *   + checked, no business profile .. 10   (a person's WhatsApp)
 *   + two sources or more ........... 15
 *   - big company (DEMAIS) .......... 20
 *   checked and not on WhatsApp ..... 0
 *   owner confirmed by profile name . 100  (ContactResolverStep, ReferralService)
 *
 * Whether a number can be messaged on WhatsApp at all is reachable(): the check when it ran;
 * before it, explicit evidence (wa.me, "WhatsApp:") or a mobile line.
 */
final class ContactScorer
{
    /**
     * One entry per number in the context: every source that found it, the best one, the explicit
     * WhatsApp evidence and the check, when it ran.
     *
     * @return array<string, array{e164: string, valor: string, line_type: string, whatsapp: bool, decisor: bool, origem: string, origens: list<string>, evidencia: ?string, check: ?array{tem: bool, business_name: ?string}}>
     */
    public static function phones(EnrichmentContext $ctx): array
    {
        $groups = [];
        foreach ($ctx->signals as $signal) {
            if ($signal->tipo === 'phone') {
                $groups[$signal->e164][] = $signal;
            }
        }

        $phones = [];
        foreach ($groups as $e164 => $signals) {
            $origens = array_values(array_unique(array_map(fn (ContactSignal $s) => $s->origem, $signals)));
            $best = $signals[0];
            foreach ($signals as $signal) {
                if (self::base($signal->origem) > self::base($best->origem)) {
                    $best = $signal;
                }
            }

            $phones[$e164] = [
                'e164'      => $e164,
                'valor'     => $best->valor,
                'line_type' => $ctx->lineType($e164),
                'whatsapp'  => (bool) array_filter($signals, fn (ContactSignal $s) => $s->whatsapp),
                'decisor'   => (bool) array_filter($signals, fn (ContactSignal $s) => $s->decisor),
                'origem'    => $best->origem,
                'origens'   => $origens,
                'evidencia' => self::evidence($signals),
                'check'     => $ctx->whatsapp[$e164] ?? null,
            ];
        }

        return $phones;
    }

    /**
     * @param  list<string>  $origens  every source that found the number
     * @param  bool|null  $temWhatsApp  null when not checked
     */
    public static function score(array $origens, ?string $lineType, ?bool $temWhatsApp, ?string $businessName, ?string $porte): int
    {
        if ($temWhatsApp === false || $origens === []) {
            return 0;
        }

        $cfg = config('enrichment.pontuacao');
        $score = max(array_map([self::class, 'base'], $origens))
            + ($lineType === 'mobile' ? $cfg['celular'] : 0)
            + ($temWhatsApp === true && $businessName === null ? $cfg['sem_business_name'] : 0)
            // Two registry records are one source: both were written at the same office.
            + (count(array_unique(array_map(fn (string $o) => str_starts_with($o, 'cnpj_') ? 'cnpj' : $o, $origens))) >= 2 ? $cfg['varias_fontes'] : 0)
            + ($porte === 'DEMAIS' ? $cfg['porte_demais'] : 0);

        return max(0, min(100, $score));
    }

    /** Whether it can be messaged on WhatsApp: the check says; unchecked, explicit evidence or a mobile line. */
    public static function reachable(?bool $temWhatsApp, bool $evidence, ?string $lineType): bool
    {
        return $temWhatsApp ?? ($evidence || $lineType === 'mobile');
    }

    /** The best score among the numbers found so far that can be messaged (0 when none). */
    public static function best(EnrichmentContext $ctx, ?string $porte): int
    {
        $best = 0;
        foreach (self::phones($ctx) as $phone) {
            $tem = $phone['check']['tem'] ?? null;
            if (self::reachable($tem, $phone['whatsapp'], $phone['line_type'])) {
                $best = max($best, self::score($phone['origens'], $phone['line_type'], $tem, $phone['check']['business_name'] ?? null, $porte));
            }
        }

        return $best;
    }

    public static function base(string $origem): int
    {
        return (int) (config("enrichment.pontuacao.base.{$origem}") ?? config('enrichment.pontuacao.base_outros', 20));
    }

    /** @param list<ContactSignal> $signals */
    private static function evidence(array $signals): ?string
    {
        $parts = array_values(array_unique(array_filter(array_map(fn (ContactSignal $s) => $s->evidencia ?? $s->origem, $signals))));

        return $parts ? mb_substr(implode(' | ', $parts), 0, 255) : null;
    }
}
