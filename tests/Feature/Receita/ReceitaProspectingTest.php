<?php

namespace Tests\Feature\Receita;

use App\Jobs\FindInternetLeadsJob;
use App\Livewire\Prospecting\ProspectingWizard;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Models\User;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Prospecting\ProspectingService;
use App\Services\Prospecting\ReceitaProspecting;
use App\Services\Scoring\LeadScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

class ReceitaProspectingTest extends TestCase
{
    use RefreshDatabase, UsesReceitaDb;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReceitaDb();
        $this->receitaImportada(['SC']);
        Http::preventStrayRequests();
        Queue::fake();
        $this->empresa = Empresa::create([
            'user_id' => User::factory()->create()->id, 'nome' => 'Agenda', 'country' => 'BR',
            'descricao_empresa' => 'Sistema de agendamento para salões', 'tipo_cliente_alvo' => 'Salões de beleza',
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReceitaDb();
        parent::tearDown();
    }

    public function test_registry_filters_cnae_city_size_and_opening_without_map_or_coordinates(): void
    {
        $this->receitaEstabelecimento('12345678000195', ['nome_fantasia' => 'Salão Exemplo', 'data_inicio' => '2026-04-01', 'telefone1' => '47999998888'], mei: true);
        $this->receitaEstabelecimento('22333444000181', ['data_inicio' => '2026-04-01'], mei: false);
        $this->receitaEstabelecimento('33444555000181', ['data_inicio' => '2026-04-01', 'municipio' => 'blumenau'], mei: true);
        $this->receitaEstabelecimento('44555666000181', ['data_inicio' => '2026-04-01', 'cnae' => '1234567'], mei: true);
        $this->receitaEstabelecimento('55666777000181', ['data_inicio' => '2015-01-01'], mei: true);

        $search = $this->search(['portes' => ['MEI'], 'abertura_desde' => '2026-01-01', 'abertura_ate' => '2026-12-31']);
        $this->mock(LeadScoringService::class)->shouldReceive('evaluate')->once();
        $this->mock(LeadEnrichmentService::class)->shouldReceive('queueSearch')->once();
        config(['places.provider' => 'google', 'services.google_places.key' => '']);
        $result = app(ProspectingService::class)->run($search);

        $this->assertSame('done', $result->status);
        $this->assertSame(1, $result->results_count);
        $lead = Lead::sole();
        $this->assertSame(['12345678000195', 'receita', 'encontrado', 'receita', 'MEI'], [$lead->cnpj, $lead->external_source, $lead->cnpj_match_status, $lead->cnpj_match_metodo, $lead->porte]);
        $this->assertNull($lead->latitude);
        $this->assertNull($lead->longitude);
        $this->assertSame('9602501', $lead->dossie['cnae']);
        $this->assertDatabaseCount('contact_permissions', 0);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_repeated_search_keeps_existing_optout_and_isolates_tenants(): void
    {
        $this->receitaEstabelecimento('12345678000195');
        $service = app(ReceitaProspecting::class);
        $first = $service->discover($this->search(), 10)->sole();
        $first->update(['status' => 'descartado', 'opted_out_at' => now()]);
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $foreign = Lead::create(['empresa_id' => $other->id, 'nome' => 'Outra', 'telefone' => '', 'cnpj' => $first->cnpj]);

        $second = $service->discover($this->search(), 10)->sole();
        $this->assertSame($first->id, $second->id);
        $this->assertSame('descartado', $second->status);
        $this->assertNotNull($second->opted_out_at);
        $this->assertSame($other->id, $foreign->fresh()->empresa_id);
        $this->assertCount(0, $service->discover($this->search(['apenas_novos' => true]), 10));
        $this->assertDatabaseCount('leads', 2);
    }

    public function test_end_date_without_start_is_valid_and_unsupported_state_fails_explicitly(): void
    {
        $this->receitaEstabelecimento('12345678000195');
        $this->assertCount(1, app(ReceitaProspecting::class)->discover($this->search(['abertura_ate' => '2020-01-01']), 10));
        $result = app(ProspectingService::class)->run($this->search(['uf' => 'PE']));
        $this->assertSame(['failed', 'prospecting.receita_no_coverage'], [$result->status, $result->error]);
        Http::assertNothingSent();
    }

    public function test_wizard_queues_registry_search_without_company_geolocation(): void
    {
        Livewire::test(ProspectingWizard::class, ['empresa' => $this->empresa])
            ->set('fonte', 'receita')->set('receitaUf', 'SC')->set('receitaMunicipio', 'Brusque')
            ->set('receitaCnaes', '9602-5/01, 9602502')->set('receitaPortes', ['MEI'])
            ->call('buscar')->assertHasNoErrors()->assertSet('passo', 'resultados')
            ->assertDontSeeHtml('id="results-map"');
        $search = ProspectingSearch::sole();
        $this->assertSame(['9602501', '9602502'], $search->filtros['cnaes']);
        $this->assertSame('receita', $search->filtros['fonte']);
        $this->assertFalse($search->filtros['so_whatsapp']);
        $this->assertNull($search->latitude);
        Queue::assertPushed(FindInternetLeadsJob::class, 1);
    }

    public function test_wizard_rejects_invalid_cnae_and_out_of_coverage_state_before_queueing(): void
    {
        Livewire::test(ProspectingWizard::class, ['empresa' => $this->empresa])
            ->set('fonte', 'receita')->set('receitaUf', 'PE')->set('receitaMunicipio', 'Recife')
            ->set('receitaCnaes', '9602501')->call('buscar')->assertHasErrors('receitaUf')
            ->set('receitaUf', 'SC')->set('receitaCnaes', 'salões')->call('buscar')->assertHasErrors('receitaCnaes');
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('prospecting_searches', 0);
    }

    public function test_wizard_shows_results_when_discovery_finishes_before_dispatch_returns(): void
    {
        $this->receitaEstabelecimento('12345678000195', ['nome_fantasia' => 'Salão Fila Imediata']);
        Queue::fake()->except([FindInternetLeadsJob::class]);
        $this->mock(LeadScoringService::class)->shouldReceive('evaluate')->once();
        $this->mock(LeadEnrichmentService::class)->shouldReceive('queueSearch')->once();

        $panel = Livewire::test(ProspectingWizard::class, ['empresa' => $this->empresa])
            ->set('fonte', 'receita')->set('receitaUf', 'SC')->set('receitaMunicipio', 'Brusque')
            ->set('receitaCnaes', '9602501')->call('buscar')->assertHasNoErrors()
            ->assertSet('passo', 'resultados')->assertSee('Salão Fila Imediata');

        $this->assertSame('done', ProspectingSearch::sole()->status);
        $this->assertSame([Lead::sole()->id], $panel->get('ordem'));
        Http::assertNothingSent();
    }

    private function search(array $filters = []): ProspectingSearch
    {
        return ProspectingSearch::create([
            'empresa_id' => $this->empresa->id, 'descricao_empresa' => $this->empresa->descricao_empresa,
            'tipo_cliente' => 'Salões de beleza', 'radius_km' => 5, 'status' => 'queued',
            'filtros' => $filters + ['fonte' => 'receita', 'uf' => 'SC', 'municipio' => 'Brusque', 'cnaes' => ['9602501']],
        ]);
    }
}
