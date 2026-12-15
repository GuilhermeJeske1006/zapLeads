<?php

namespace App\Services\Enrichment\Steps;

use App\Models\Lead;
use App\Services\Enrichment\CnpjMatcher;
use App\Services\Enrichment\CnpjMatchResult;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\EnrichmentStep;

/**
 * The lead's CNPJ, for CnpjStep to read the registry with: by phone, by the site's CNPJ, or by
 * name and address (CnpjMatcher). Ambiguous leads keep their candidates for the user; a CNPJ the
 * user chose is never replaced.
 */
class CnpjMatchStep implements EnrichmentStep
{
    public function __construct(
        private readonly CnpjMatcher $matcher,
    ) {}

    public function run(Lead $lead, EnrichmentContext $ctx): void
    {
        if ($ctx->region !== 'BR' || in_array($lead->cnpj_match_metodo, ['manual', 'receita'], true)) {
            $ctx->recordStep('skipped', 'identity_preserved');

            return;
        }

        $result = $this->matcher->match($lead, $ctx->phones());
        $ctx->recordStep(match ($result->status) {
            CnpjMatchResult::ENCONTRADO => 'completed',
            CnpjMatchResult::AMBIGUO => 'ambiguous',
            default => $this->matcher->unavailable ? 'unavailable' : 'not_found',
        }, source: $result->metodo);

        $lead->fill([
            'cnpj_match_status' => $result->status,
            'cnpj_match_metodo' => $result->metodo,
            'cnpj_match_score' => $result->score,
            'cnpj_candidatos' => $result->candidatos ?: null,
        ]);

        // Otherwise a CNPJ found earlier stays: one search doesn't undo another.
        if ($result->status === CnpjMatchResult::ENCONTRADO) {
            $lead->cnpj = $result->cnpj;
        }
    }
}
