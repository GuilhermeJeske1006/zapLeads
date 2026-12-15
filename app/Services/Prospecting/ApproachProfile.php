<?php

namespace App\Services\Prospecting;

use App\Models\Empresa;
use App\Models\Lead;
use App\Support\NomeNormalizer;

/**
 * How to talk to this lead: the kind of company (its porte), who its customers are and its ramo,
 * read from what we already know (config/approach.php), plus what the seller wants stressed with
 * that kind of lead (empresas.abordagens_segmento). Goes to the AI as "perfil_de_abordagem" in the
 * lead's data, for the first message, the follow-ups and the replies.
 *
 * Only what the data supports: no ramo, no porte or no customer type simply leaves that key out.
 */
final class ApproachProfile
{
    public const MAX_OVERRIDES = 8;

    public const INSTRUCTIONS = <<<'RULES'
ADAPTAÇÃO AO PERFIL:
- perfil_de_abordagem diz com quem você fala: o porte da empresa (tipo_de_empresa), quem é o cliente dela (tipo_de_cliente) e o ramo. Escreva como quem conhece esse dia a dia: vocabulário do ramo, tom e pedido de acordo com como_abordar. Nunca cite o perfil nem diga que classificou o lead.
- temas_provaveis são hipóteses a validar com uma pergunta, nunca afirmações sobre o lead. Só os use quando fizerem sentido com a oferta da empresa vendedora.
- foco_do_segmento é a orientação da empresa vendedora para esse tipo de lead: prevalece sobre as sugestões acima, mas não sobre as regras de fatos, tom de voz e limites da oferta. exemplos_do_ramo são exemplos e pontos fortes que a empresa confirma para esse ramo: use-os só quando o contato perguntar o que a empresa faz, pedir exemplo ou vantagem.
- Sem perfil_de_abordagem, ou sem alguma de suas chaves, use um tom neutro e não presuma porte, ramo ou tipo de cliente.
RULES;

    /**
     * @return array{ramo?: string, tipo_de_empresa?: string, tipo_de_cliente?: string, como_abordar?: list<string>, temas_provaveis?: string, foco_do_segmento?: string}
     */
    public static function for(Lead $lead): array
    {
        $porte = $lead->is_mei === true ? 'MEI' : $lead->porte;
        $porteCfg = config("approach.porte.{$porte}");
        $ramo = self::ramo(self::haystack($lead));
        $cliente = $ramo['cliente'] ?? null;

        return array_filter([
            'ramo'             => $ramo['rotulo'] ?? null,
            'tipo_de_empresa'  => $porteCfg['tipo'] ?? null,
            'tipo_de_cliente'  => $cliente,
            'como_abordar'     => array_values(array_filter([
                $porteCfg['como'] ?? null,
                $cliente ? config("approach.cliente.{$cliente}") : null,
            ])) ?: null,
            'temas_provaveis'  => $ramo['temas'] ?? null,
            ...self::override($lead->empresa, $lead),
        ], fn ($value) => $value !== null && $value !== []);
    }

    /**
     * Peak-hour blackout windows (e.g. lunch rush for restaurants) for this lead's ramo.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function avoidWindows(Lead $lead): array
    {
        $ramo = self::ramo(self::haystack($lead));
        $windows = $ramo['evitar_horarios'] ?? [];

        return is_array($windows) ? array_values($windows) : [];
    }

    /**
     * What the seller wrote for the first kind of lead that matches: what to stress and examples to give.
     *
     * @return array{foco_do_segmento?: string, exemplos_do_ramo?: string}
     */
    public static function override(?Empresa $empresa, Lead $lead): array
    {
        $haystack = self::haystack($lead);

        foreach (self::normalize($empresa?->abordagens_segmento ?? []) as $row) {
            if (self::matches($haystack, self::words($row['segmentos'])) > 0) {
                return array_filter(['foco_do_segmento' => $row['foco'] ?? null, 'exemplos_do_ramo' => $row['exemplos'] ?? null]);
            }
        }

        return [];
    }

    /**
     * What the seller typed, cleaned: rows with a segment list and a focus or examples, at most MAX_OVERRIDES.
     *
     * @return list<array{segmentos: string, foco?: string, exemplos?: string}>
     */
    public static function normalize(mixed $rows): array
    {
        $clean = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $segmentos = mb_substr(trim((string) ($row['segmentos'] ?? '')), 0, 200);
            $foco = mb_substr(trim((string) ($row['foco'] ?? '')), 0, 500);
            $exemplos = mb_substr(trim((string) ($row['exemplos'] ?? '')), 0, 800);
            if ($segmentos !== '' && ($foco !== '' || $exemplos !== '')) {
                $clean[] = ['segmentos' => $segmentos] + array_filter(['foco' => $foco, 'exemplos' => $exemplos]);
            }
        }

        return array_slice($clean, 0, self::MAX_OVERRIDES);
    }

    /** The ramo whose longest keyword is found in the lead's text; the first on a tie. */
    private static function ramo(string $haystack): array
    {
        $best = [0, []];
        foreach (config('approach.ramos') as $ramo) {
            $score = self::matches($haystack, $ramo['palavras']);
            if ($score > $best[0]) {
                $best = [$score, $ramo];
            }
        }

        return $best[1];
    }

    /** Length of the longest of $words found in $haystack, 0 when none. @param list<string> $words */
    private static function matches(string $haystack, array $words): int
    {
        $longest = 0;
        foreach ($words as $word) {
            $word = NomeNormalizer::lugar(str_replace('_', ' ', $word));
            if ($word === '') {
                continue;
            }
            // Short words only whole ("bar" is not "barbearia"); longer ones also as the start of a word ("padaria" in "padarias").
            $pattern = strlen($word) >= 5 ? '/\b' . preg_quote($word, '/') . '/' : '/\b' . preg_quote($word, '/') . '\b/';
            if (preg_match($pattern, $haystack) === 1) {
                $longest = max($longest, strlen($word));
            }
        }

        return $longest;
    }

    /** @return list<string> */
    private static function words(string $segmentos): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;\n]+/', $segmentos) ?: [])));
    }

    /** Segment, categories, name and CNAE of the lead, as one plain text. */
    private static function haystack(Lead $lead): string
    {
        $dossie = $lead->dossie ?? [];
        $parts = [$lead->nome, $dossie['segmento'] ?? null, ...(array) ($lead->ai_insights['types'] ?? []), ...(array) ($dossie['cnae'] ?? [])];
        $flat = [];
        array_walk_recursive($parts, function ($part) use (&$flat) {
            if (is_string($part)) {
                $flat[] = $part;
            }
        });

        return NomeNormalizer::lugar(str_replace('_', ' ', implode(' ', $flat)));
    }
}
