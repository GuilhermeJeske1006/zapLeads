<?php

namespace Tests\Feature\Enrichment;

use App\Models\ProspectingSearch;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Enrichment\Steps\CnpjMatchStep;
use App\Services\Enrichment\Steps\CnpjStep;
use App\Services\Enrichment\Steps\WebsiteScrapeStep;
use App\Services\Enrichment\Steps\WhatsAppCheckStep;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use RuntimeException;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class EnrichmentDiagnosticsTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    public function test_failed_source_is_partial_and_retry_clears_failure_without_exposing_errors(): void
    {
        $lead = $this->lead($this->empresa());
        $this->mock(WebsiteScrapeStep::class)->shouldReceive('run')->once()->andThrow(new RuntimeException('private-provider-token'));
        foreach ([CnpjMatchStep::class, CnpjStep::class, WhatsAppCheckStep::class] as $step) {
            $this->mock($step)->shouldReceive('run')->twice()->andReturnUsing(fn ($lead, EnrichmentContext $ctx) => $ctx->recordStep('not_found'));
        }

        app(LeadEnrichmentService::class)->enrich($lead, free: true);
        $lead->refresh();
        $this->assertSame('partial', $lead->enrichment_status);
        $this->assertSame('failed', $lead->dossie['enrichment']['steps']['WebsiteScrapeStep']['status']);
        $this->assertSame('not_found', $lead->dossie['enrichment']['steps']['CnpjStep']['status']);
        $this->assertStringNotContainsString('private-provider-token', json_encode($lead->dossie));

        $this->mock(WebsiteScrapeStep::class)->shouldReceive('run')->once();
        app(LeadEnrichmentService::class)->enrich($lead, free: true);
        $this->assertSame('done', $lead->fresh()->enrichment_status);
        $this->assertSame('completed', $lead->fresh()->dossie['enrichment']['steps']['WebsiteScrapeStep']['status']);
    }

    public function test_partial_enrichment_can_retry_after_six_hours_without_waiting_thirty_days(): void
    {
        Bus::fake();
        $empresa = $this->empresa();
        $search = ProspectingSearch::create(['empresa_id' => $empresa->id, 'descricao_empresa' => 'Sistema de agenda', 'tipo_cliente' => 'Salões', 'radius_km' => 5, 'status' => 'running']);
        $old = $this->lead($empresa, ['prospecting_search_id' => $search->id, 'enrichment_status' => 'partial', 'enriched_at' => now()->subHours(7)]);
        $recent = $this->lead($empresa, ['prospecting_search_id' => $search->id, 'enrichment_status' => 'partial', 'enriched_at' => now()->subHours(1)]);
        app(LeadEnrichmentService::class)->queueSearch($search);
        Bus::assertBatched(fn (PendingBatch $batch) => $batch->jobs->count() === 1 && $batch->jobs->first()->leadId === $old->id);
        $this->assertSame('partial', $recent->fresh()->enrichment_status);
    }
}
