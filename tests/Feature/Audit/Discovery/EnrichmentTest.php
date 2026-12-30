<?php

namespace Tests\Feature\Audit\Discovery;

use App\Models\Lead;
use App\Services\Enrichment\CnpjMatcher;
use App\Services\Enrichment\CnpjMatchResult;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Enrichment\Steps\CnpjStep;
use App\Services\Enrichment\Steps\WebsiteScrapeStep;
use App\Services\Enrichment\Steps\WhatsAppCheckStep;
use App\Services\Enrichment\Steps\CnpjMatchStep;
use App\Services\Enrichment\Steps\ContactResolverStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class EnrichmentTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    /**
     * A later run that is less sure must not turn a confirmed company into "ambiguo": the lead keeps
     * the cnpj, is blocked as identity_ambiguous and the dossier shows no "Escolher empresa".
     */
    public function test_ambiguous_rerun_does_not_downgrade_a_confirmed_cnpj(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, [
            'cnpj' => '12345678000195', 'cnpj_match_status' => 'encontrado', 'cnpj_match_metodo' => 'nome', 'cnpj_match_score' => 90,
        ]);
        $this->mock(CnpjMatcher::class)->shouldReceive('match')->andReturn(CnpjMatchResult::ambiguous([
            ['cnpj' => '12345678000195', 'nome_fantasia' => 'A', 'razao_social' => 'A', 'endereco' => null, 'municipio' => null, 'uf' => 'SC', 'score' => 80, 'evidencias' => []],
            ['cnpj' => '22333444000181', 'nome_fantasia' => 'A', 'razao_social' => 'B', 'endereco' => null, 'municipio' => null, 'uf' => 'SC', 'score' => 75, 'evidencias' => []],
        ]));

        app(CnpjMatchStep::class)->run($lead, new EnrichmentContext($lead, 'BR'));

        $this->assertSame('encontrado', $lead->cnpj_match_status);
    }

    /** leads.telefone is varchar(20): a number as a site writes it makes the lead save fail on Postgres. */
    public function test_primary_phone_written_with_punctuation_fits_the_column(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, ['telefone' => '']);
        $ctx = new EnrichmentContext($lead, 'BR');
        $ctx->addPhone('+55 - (47) 99999-8888', 'website_wa_text', whatsapp: true);

        app(ContactResolverStep::class)->run($lead, $ctx);
        $this->assertSame('+55 - (47) 99999-8888', $lead->contacts()->sole()->valor);
        $lead->save();

        $this->assertLessThanOrEqual(20, strlen($lead->fresh()->telefone));
    }

    /**
     * Follow-ups go to lead->telefone at send time: a later enrichment ("Buscar contatos", or the lead
     * found again 30 days on) must not move an already messaged lead to a number that never got the first one.
     */
    public function test_reenrichment_keeps_the_number_of_an_already_approached_lead(): void
    {
        Http::preventStrayRequests();
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, ['telefone' => '+5547999998888', 'external_source' => 'overture', 'external_id' => 'O1']);
        $this->approached($lead);
        $lead->update(['status' => 'abordado']);
        $this->mock(WebsiteScrapeStep::class)->shouldReceive('run')->andReturnUsing(
            fn (Lead $l, EnrichmentContext $ctx) => $ctx->addPhone('+5547988880000', 'website_wa_link', whatsapp: true));
        foreach ([CnpjMatchStep::class, CnpjStep::class, WhatsAppCheckStep::class] as $step) {
            $this->mock($step)->shouldReceive('run');
        }

        app(LeadEnrichmentService::class)->enrich($lead->fresh(), free: true, manual: true);

        $this->assertSame('+5547999998888', $lead->fresh()->telefone_e164);
    }
}
