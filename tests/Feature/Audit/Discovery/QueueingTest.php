<?php

namespace Tests\Feature\Audit\Discovery;

use App\Jobs\EnrichLeadJob;
use App\Models\ProspectingSearch;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Enrichment\Steps\ContactResolverStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class QueueingTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    /** A customer found again by a search is not enriched (nor paid for) again. */
    public function test_search_does_not_enrich_a_customer_again(): void
    {
        Bus::fake();
        $empresa = $this->empresa();
        $search = $this->search($empresa);
        $this->lead($empresa, ['status' => 'convertido', 'prospecting_search_id' => $search->id]);

        app(LeadEnrichmentService::class)->queueSearch($search);

        Bus::assertNothingBatched();
    }

    /** Stock older than contact_valid_days can't be written to, and the autopilot's searches skip it. */
    public function test_autopilot_search_checks_stale_stock_again_without_paid_steps(): void
    {
        Bus::fake();
        $empresa = $this->empresa();
        $stale = $this->lead($empresa, ['enriched_at' => now()->subDays(40), 'enrichment_status' => 'done']);
        $fresh = $this->lead($empresa, ['enriched_at' => now()->subDays(5), 'enrichment_status' => 'done']);
        $approached = $this->lead($empresa, ['status' => 'abordado', 'enriched_at' => now()->subDays(40), 'enrichment_status' => 'done']);

        app(LeadEnrichmentService::class)->queueSearch($this->search($empresa, ['piloto' => true]));

        Bus::assertDispatched(EnrichLeadJob::class, fn ($job) => $job->leadId === $stale->id && $job->free);
        Bus::assertNotDispatched(EnrichLeadJob::class, fn ($job) => in_array($job->leadId, [$fresh->id, $approached->id], true));
    }

    public function test_two_jobs_of_one_lead_do_not_run_at_the_same_time(): void
    {
        Http::preventStrayRequests();
        $job = new EnrichLeadJob(123);
        $lock = collect($job->middleware())->first(fn ($m) => $m instanceof WithoutOverlapping);
        $this->assertNotNull($lock);
        $this->assertTrue(Cache::lock($lock->getLockKey($job), 60)->get());

        $job->withFakeQueueInteractions();
        $ran = false;
        $lock->handle($job, function () use (&$ran) {
            $ran = true;
        });

        $this->assertFalse($ran);
        $job->assertReleased(45);
    }

    /** The team passed the owner's number on: that one may replace the number first written to. */
    public function test_number_passed_on_in_the_conversation_replaces_the_approached_one(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, ['telefone' => '+5547999998888', 'external_source' => 'overture', 'external_id' => 'O1']);
        app(LeadEnrichmentService::class)->addPhones($lead, [], 'overture');
        $this->approached($lead);

        app(LeadEnrichmentService::class)->addPhones($lead->fresh(), ['+5547988880000'], 'indicacao', decisor: true);

        $this->assertSame('+5547988880000', $lead->fresh()->telefone_e164);

        // Scoring everything again (leads:rescore-contacts) moves nothing.
        app(ContactResolverStep::class)->rescore($lead = $lead->fresh());
        $lead->save();
        $this->assertSame('+5547988880000', $lead->fresh()->telefone_e164);
    }

    private function search($empresa, array $filtros = []): ProspectingSearch
    {
        return ProspectingSearch::create([
            'empresa_id' => $empresa->id, 'descricao_empresa' => 'Sistema', 'tipo_cliente' => 'barbearias',
            'radius_km' => 5, 'status' => 'running', 'keywords' => [], 'filtros' => $filtros,
        ]);
    }
}
