<?php

namespace Tests\Feature\Audit\Discovery;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Models\User;
use App\Services\AIService;
use App\Services\Prospecting\ProspectingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MapSearchTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['places.provider' => 'google', 'services.google_places.key' => 'test-key']);
        Bus::fake();
        Http::preventStrayRequests();
        $ai = $this->mock(AIService::class);
        $ai->shouldReceive('gerarKeywordsProspeccao')->andReturn(['barbearia']);
        $ai->shouldReceive('avaliarLeads')->andReturn([]);
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda', 'cidade' => 'Blumenau']);
    }

    /** An approached lead (not yet enriched) keeps its number when the map lists another one. */
    public function test_new_search_does_not_change_the_number_of_an_approached_lead(): void
    {
        $lead = $this->existing(['status' => 'abordado']);
        $this->fakePlace(['internationalPhoneNumber' => '+55 47 98888-0000']);

        $this->search();

        $this->assertSame('+5547999998888', $lead->fresh()->telefone_e164);
    }

    public function test_new_search_does_not_erase_the_number_when_the_map_has_none(): void
    {
        $lead = $this->existing(['status' => 'novo']);
        $this->fakePlace([]);

        $this->search();

        $this->assertSame('+5547999998888', $lead->fresh()->telefone_e164);
    }

    /** A provider outage is not "there is nothing there": the autopilot would mark the pair used up for 30 days. */
    public function test_provider_server_error_does_not_end_the_search_as_done_with_no_results(): void
    {
        Http::fake(['places.googleapis.com/*' => Http::response(['error' => ['message' => 'backend']], 503)]);

        $search = $this->search();

        $this->assertSame('failed', $search->status);
    }

    /** leads.website is varchar(255): on Postgres the whole lead is dropped by the per-place catch. */
    public function test_long_website_url_is_cut_to_the_column_size(): void
    {
        $this->fakePlace(['internationalPhoneNumber' => '+55 47 99999-8888', 'websiteUri' => 'https://exemplo.com.br/?utm=' . str_repeat('a', 300)]);

        $this->search();

        $lead = Lead::where('empresa_id', $this->empresa->id)->first();
        $this->assertNotNull($lead, 'lead was dropped');
        $this->assertLessThanOrEqual(255, mb_strlen((string) $lead->website));
    }

    private function existing(array $attributes): Lead
    {
        return Lead::create($attributes + [
            'empresa_id' => $this->empresa->id, 'nome' => 'Barbearia', 'telefone' => '+55 47 99999-8888',
            'source' => 'internet', 'external_source' => 'google_places', 'external_id' => 'P1',
        ]);
    }

    private function fakePlace(array $extra): void
    {
        Http::fake(['places.googleapis.com/*' => Http::response(['places' => [$extra + [
            'id' => 'P1', 'displayName' => ['text' => 'Barbearia'], 'location' => ['latitude' => -26.91, 'longitude' => -49.0],
        ]]])]);
    }

    private function search(): ProspectingSearch
    {
        $search = ProspectingSearch::create([
            'empresa_id' => $this->empresa->id, 'descricao_empresa' => 'Sistema de agendamento', 'tipo_cliente' => 'barbearias',
            'latitude' => -26.9, 'longitude' => -49.0, 'radius_km' => 5, 'status' => 'queued', 'keywords' => [], 'filtros' => [],
        ]);

        return app(ProspectingService::class)->run($search, 10, -26.9, -49.0, 'Blumenau')->fresh();
    }
}
