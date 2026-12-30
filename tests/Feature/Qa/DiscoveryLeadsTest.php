<?php

namespace Tests\Feature\Qa;

use App\Jobs\EnrichLeadJob;
use App\Livewire\Leads\LeadsTable;
use App\Models\Conversation;
use App\Models\ProspectingSearch;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Prospecting\ContactEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** QA of prospecting steps 1-3. Also run on Postgres (DB_CONNECTION=pgsql): production is not SQLite. */
class DiscoveryLeadsTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_name_search_ignores_case(): void
    {
        $empresa = $this->empresa();
        $this->lead($empresa, ['nome' => 'Pizzaria Bella Napoli']);
        $this->actingAs($empresa->user);

        Livewire::test(LeadsTable::class, ['empresa' => $empresa])
            ->set('search', 'bella')
            ->assertSee('Pizzaria Bella Napoli');
    }

    public function test_distance_filter_lists_the_leads_inside_the_radius(): void
    {
        $empresa = $this->empresa();
        $this->lead($empresa, ['nome' => 'Lanches Perto', 'latitude' => -26.9200, 'longitude' => -49.0660]);
        $this->lead($empresa, ['nome' => 'Lanches Longe', 'latitude' => -27.6000, 'longitude' => -48.5500]);
        $this->actingAs($empresa->user);

        Livewire::test(LeadsTable::class, ['empresa' => $empresa])
            ->call('setGeoCenter', -26.9194, -49.0661)
            ->assertSee('Lanches Perto')
            ->assertDontSee('Lanches Longe');
    }

    public function test_a_blocked_conversation_on_any_number_counts_as_opt_out(): void
    {
        $empresa = $this->empresa();
        $first = $this->channel($empresa);
        $second = $this->channel($empresa);
        $lead = $this->lead($empresa);
        foreach ([[$first, 'active'], [$second, 'blocked']] as [$channel, $status]) {
            Conversation::create(['empresa_id' => $empresa->id, 'whatsapp_channel_id' => $channel->id,
                'telefone' => $lead->telefone, 'status' => $status, 'channel_scope_id' => $channel->id]);
        }
        $this->assertSame(2, Conversation::count());

        $this->assertSame('opted_out', app(ContactEligibility::class)->reason($lead, requiresPermission: false));
    }

    public function test_a_new_search_does_not_enrich_discarded_or_opted_out_leads_again(): void
    {
        Bus::fake();
        $empresa = $this->empresa();
        $search = ProspectingSearch::create(['empresa_id' => $empresa->id, 'descricao_empresa' => 'Veddi', 'tipo_cliente' => 'pizzarias', 'status' => 'processing',
            'latitude' => -26.9194, 'longitude' => -49.0661, 'radius_km' => 5]);
        $new = $this->lead($empresa, ['prospecting_search_id' => $search->id]);
        $this->lead($empresa, ['prospecting_search_id' => $search->id, 'status' => 'descartado']);
        $this->lead($empresa, ['prospecting_search_id' => $search->id, 'opted_out_at' => now()]);

        app(LeadEnrichmentService::class)->queueSearch($search);

        Bus::assertBatched(fn ($batch) => $batch->jobs->map->leadId->all() === [$new->id]);
    }

    public function test_a_job_skipped_by_the_pause_does_not_leave_the_lead_pending(): void
    {
        $empresa = $this->empresa();
        $never = $this->lead($empresa, ['enrichment_status' => 'pending']);
        $again = $this->lead($empresa, ['enrichment_status' => 'pending', 'enriched_at' => now()->subDays(40),
            'dossie' => ['enrichment' => ['status' => 'partial']]]);
        $empresa->forceFill(['operacao_pausada_at' => now()])->save();

        foreach ([$never, $again] as $lead) {
            (new EnrichLeadJob($lead->id))->handle(app(LeadEnrichmentService::class));
        }

        $this->assertNull($never->fresh()->enrichment_status);
        $this->assertSame('partial', $again->fresh()->enrichment_status);
    }

    /** The web research's summary and source name the person who runs the business. */
    public function test_the_purge_removes_what_the_web_research_said_about_the_owner(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, ['status' => 'descartado', 'dossie' => [
            'cnae' => '5611-2/01', 'decisor_fonte' => 'https://exemplo.com/quem-somos',
            'pesquisa_web' => ['resumo' => 'O dono é João da Silva.', 'fontes' => []],
        ]]);
        $lead->forceFill(['descartado_em' => now()->subDays(120)])->save();

        $this->artisan('leads:purge-discarded')->assertSuccessful();

        $this->assertSame(['cnae' => '5611-2/01'], $lead->fresh()->dossie);
    }
}
