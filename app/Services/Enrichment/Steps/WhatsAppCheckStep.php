<?php

namespace App\Services\Enrichment\Steps;

use App\Models\Lead;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\EnrichmentStep;
use App\Services\Enrichment\WhatsAppNumberChecker;

/**
 * Asks WhatsApp, through the empresa's linked number, which of the lead's numbers have WhatsApp
 * and which are business accounts: the numbers found now and those kept from earlier runs.
 */
class WhatsAppCheckStep implements EnrichmentStep
{
    public function __construct(
        private readonly WhatsAppNumberChecker $checker,
    ) {}

    public function run(Lead $lead, EnrichmentContext $ctx): void
    {
        $phones = array_values(array_unique([
            ...$ctx->phones(),
            ...$lead->contacts()->whereIn('tipo', ['whatsapp', 'telefone'])->whereNotNull('valor_e164')->pluck('valor_e164')->all(),
        ]));

        if ($phones !== [] && $lead->empresa !== null) {
            $ctx->whatsapp = $this->checker->check($lead->empresa, $phones);
            $missing = array_diff($phones, array_keys($ctx->whatsapp));
            $ctx->recordStep($missing ? 'unavailable' : 'completed', $missing ? 'whatsapp_unchecked' : null, 'whatsapp');
        } else {
            $ctx->recordStep('skipped', 'no_phone');
        }
    }
}
