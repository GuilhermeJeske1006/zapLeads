<?php

namespace Tests\Feature;

use App\Jobs\EnrichLeadJob;
use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Models\User;
use App\Services\AIService;
use App\Services\Prospecting\ProspectingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Bus\PendingBatch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProspectingServiceTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = -26.9;
    private const LNG = -49.0;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        config(['places.provider' => 'google', 'services.google_places.key' => 'test-key']);
        Bus::fake();
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Embalagens SC', 'cidade' => 'Blumenau']);
    }

    public function test_takes_turns_between_keywords_and_drops_places_outside_radius(): void
    {
        $this->keywords(['padaria', 'confeitaria']);
        $this->fakePlaces([
            'padaria'     => [$this->places('P', 20), $this->places('Q', 5)],
            // C2 sits in the corner of the search rectangle, ~6 km away.
            'confeitaria' => [[$this->place('C1', 0.01), $this->place('C2', 0.04, 0.04)]],
        ]);

        $search = $this->runSearch(radiusKm: 5, maxResults: 6);

        $this->assertSame(['P1', 'C1', 'P2', 'P3', 'P4', 'P5'], Lead::orderBy('id')->pluck('external_id')->all());
        $this->assertSame(['google_places'], Lead::distinct()->pluck('external_source')->all());
        Http::assertSentCount(2);
        $this->assertSame('done', $search->status);
        $this->assertSame(6, $search->results_count);
    }

    public function test_google_receives_the_requested_radius_above_fifty_kilometers(): void
    {
        $this->keywords(['padaria']);
        $this->fakePlaces(['padaria' => [[$this->place('DISTANT', 1.0)]]]);

        $search = $this->runSearch(radiusKm: 250);

        $this->assertSame(1, $search->results_count);
        Http::assertSent(function (Request $request) {
            $rectangle = $request->data()['locationRestriction']['rectangle'] ?? null;

            return $rectangle
                && abs($rectangle['high']['latitude'] - (self::LAT + 250_000 / 111_320)) < 0.00001;
        });
    }

    public function test_global_radius_keeps_provider_coordinates_valid(): void
    {
        $this->keywords(['padaria']);
        $this->fakePlaces(['padaria' => [[$this->place('GLOBAL', 1.0)]]]);

        $search = $this->runSearch(radiusKm: 1.0e20);

        $this->assertSame('done', $search->status);
        Http::assertSent(fn (Request $request) => ($request->data()['locationRestriction']['rectangle'] ?? null) === [
            'low' => ['latitude' => -90, 'longitude' => -180],
            'high' => ['latitude' => 90, 'longitude' => 180],
        ]);
    }

    public function test_pages_through_results_when_keywords_run_short(): void
    {
        $this->keywords(['padaria']);
        $this->fakePlaces(['padaria' => [$this->places('P', 3), $this->places('Q', 2)]]);

        $this->runSearch(radiusKm: 5);

        $this->assertSame(5, Lead::count());
        Http::assertSent(fn (Request $request) => ($request->data()['pageToken'] ?? null) === 'padaria#1');
        Http::assertSent(function (Request $request) {
            $rectangle = $request->data()['locationRestriction']['rectangle'] ?? null;

            return $rectangle
                && $rectangle['low']['latitude'] < self::LAT && $rectangle['high']['latitude'] > self::LAT
                && $rectangle['low']['longitude'] < self::LNG && $rectangle['high']['longitude'] > self::LNG
                && str_contains($request->header('X-Goog-FieldMask')[0], 'nextPageToken');
        });
    }

    public function test_new_search_keeps_insights_of_known_lead_and_rescores_it(): void
    {
        $lead = Lead::create([
            'empresa_id'      => $this->empresa->id,
            'nome'            => 'Padaria Central',
            'telefone'        => '+55 47 3322-1100',
            'source'          => 'internet',
            'external_source' => 'google_places',
            'external_id'     => 'P1',
            'lead_score'      => 87,
            'status'          => 'contatado',
            'ai_insights'     => ['match_score' => 90, 'match_motivo' => 'Compra embalagens toda semana'],
        ]);
        $this->keywords(['padaria']);
        $this->fakePlaces(['padaria' => [[$this->place('P1', 0.01, rating: 4.8)]]]);

        $search = $this->runSearch();

        $lead->refresh();
        $breakdown = $lead->ai_insights['score_breakdown'];
        $this->assertSame('done', $search->status);
        $this->assertSame(1, Lead::count());
        $this->assertSame('contatado', $lead->status);
        $this->assertSame($search->id, $lead->prospecting_search_id);
        $this->assertSame(90, $lead->ai_insights['match_score']);
        $this->assertSame(4.8, $lead->ai_insights['rating']);
        // The AI didn't answer: fit from the earlier search, plus distance (the place has no phone).
        $this->assertSame([90, 0, null], [$breakdown['fit'], $breakdown['contatabilidade'], $breakdown['dor']]);
        $this->assertSame((int) round(0.40 * 90 + 0.15 * $breakdown['proximidade']), $lead->lead_score);
    }

    public function test_queues_enrichment_of_the_best_fit_leads_not_enriched_recently(): void
    {
        config(['services.enrichment.top_n' => 2]);
        Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Já enriquecida', 'telefone' => '', 'source' => 'internet',
            'external_source' => 'google_places', 'external_id' => 'P1', 'enriched_at' => now()->subDays(3),
        ]);
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('gerarKeywordsProspeccao')->andReturn(['padaria']);
        $ai->shouldReceive('avaliarLeads')->andReturnUsing(fn (array $empresa, array $leads) => array_map(
            fn (array $lead) => ['id' => $lead['id'], 'fit' => (int) substr($lead['nome'], -1) * 10, 'motivo' => 'ok', 'dor' => 0, 'dor_provavel' => null, 'gancho' => null],
            $leads,
        ));
        $this->app->instance(AIService::class, $ai);
        $this->fakePlaces(['padaria' => [$this->places('P', 4)]]);

        $this->runSearch();

        $expected = Lead::whereIn('external_id', ['P4', 'P3'])->orderByDesc('external_id')->pluck('id')->all();
        Bus::assertBatched(fn (PendingBatch $batch) => $batch->queue() === 'enrichment'
            && array_map(fn (EnrichLeadJob $job) => $job->leadId, $batch->jobs->all()) === $expected);
        $this->assertSame(['P3', 'P4'], Lead::where('enrichment_status', 'pending')->orderBy('external_id')->pluck('external_id')->all());
    }

    public function test_new_search_keeps_the_phone_chosen_by_enrichment(): void
    {
        $lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Padaria Central', 'telefone' => '(47) 99999-8888', 'source' => 'internet',
            'external_source' => 'google_places', 'external_id' => 'P1', 'enriched_at' => now()->subDay(),
        ]);
        $this->keywords(['padaria']);
        $this->fakePlaces(['padaria' => [[$this->place('P1', 0.01) + ['internationalPhoneNumber' => '+55 47 3322-1100']]]]);

        $this->runSearch();

        $this->assertSame('(47) 99999-8888', $lead->fresh()->telefone);
    }

    public function test_search_is_charged_for_each_places_page_and_keeps_the_total(): void
    {
        config(['services.enrichment.top_n' => 0]); // nothing to enrich: the search finishes here
        $this->keywords(['padaria', 'confeitaria']);
        $this->fakePlaces(['padaria' => [$this->places('P', 2), $this->places('Q', 1)], 'confeitaria' => [$this->places('C', 1)]]);

        $search = $this->runSearch();

        $usages = ApiUsage::all();
        $this->assertCount(3, $usages);
        $this->assertSame([['google_places', 'text_search_enterprise', $search->id, $this->empresa->id, 'busca']], $usages
            ->map(fn ($u) => [$u->servico, $u->sku, $u->prospecting_search_id, $u->empresa_id, $u->origem])->unique()->values()->all());
        $this->assertSame('done', $search->stage);
        $this->assertEqualsWithDelta(3 * 0.035, $search->custos['total_usd'], 1e-9);
    }

    public function test_search_fails_with_a_reason_when_google_refuses_the_key(): void
    {
        $this->keywords(['padaria', 'confeitaria']);
        Http::fake(['places.googleapis.com/*' => Http::response(['error' => [
            'code'    => 403,
            'message' => 'Requests to this API places.googleapis.com method google.maps.places.v1.Places.SearchText are blocked.',
            'status'  => 'PERMISSION_DENIED',
        ]], 403)]);

        $search = $this->runSearch();

        $this->assertSame('failed', $search->status);
        $this->assertSame('messages.search_error_places_denied', $search->error);
        // The key is refused for every keyword: stop at the first call.
        Http::assertSentCount(1);
        $this->assertSame(0, Lead::count());
    }

    public function test_a_keyword_that_fails_for_another_reason_does_not_stop_the_search(): void
    {
        $this->keywords(['padaria', 'confeitaria']);
        Http::fake(['places.googleapis.com/*' => fn (Request $request) => $request->data()['textQuery'] === 'padaria'
            ? Http::response(['error' => ['code' => 500, 'message' => 'Internal error']], 500)
            : Http::response(['places' => [$this->place('C1', 0.01)]])]);

        $search = $this->runSearch();

        $this->assertSame('done', $search->status);
        $this->assertSame(['C1'], Lead::pluck('external_id')->all());
    }

    #[DataProvider('placeLabels')]
    public function test_leads_of_another_place_take_its_city_never_the_empresa_city(string $label, ?string $city): void
    {
        $this->keywords(['padaria']);
        $this->fakePlaces(['padaria' => [$this->places('P', 1)]]);

        $this->runSearch(label: $label);

        $this->assertSame($city, Lead::sole()->cidade);
    }

    public static function placeLabels(): array
    {
        return [
            'city and state name' => ['Maringá, Paraná, Brasil', 'Maringá'],
            'postal code with state' => ['Av. Brasil, Maringá - Paraná 87013, Brasil', 'Maringá'],
            'postal code on its own' => ['Rua X, Centro, Recife - Pernambuco, 52190, Brasil', 'Recife'],
            'slash' => ['Joinville/SC', 'Joinville'],
            'coordinates' => ['-23.42000, -51.93000', null],
        ];
    }

    private function runSearch(float $radiusKm = 5, int $maxResults = 60, string $label = 'Blumenau - SC, Brasil'): ProspectingSearch
    {
        $search = ProspectingSearch::create([
            'empresa_id'        => $this->empresa->id,
            'descricao_empresa' => 'Fornecedor de embalagens para alimentos',
            'tipo_cliente'      => 'Padarias e confeitarias',
            'latitude'          => self::LAT,
            'longitude'         => self::LNG,
            'radius_km'         => $radiusKm,
            'keywords'          => [],
            'status'            => 'queued',
        ]);

        return app(ProspectingService::class)->run($search, $maxResults, self::LAT, self::LNG, $label);
    }

    private function keywords(array $keywords): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('gerarKeywordsProspeccao')->andReturn($keywords);
        $ai->shouldReceive('avaliarLeads')->andReturn([]);
        $this->app->instance(AIService::class, $ai);
    }

    /** @param array<string, array<int, array>> $pagesByKeyword keyword => its pages of places */
    private function fakePlaces(array $pagesByKeyword): void
    {
        Http::fake(['places.googleapis.com/*' => function (Request $request) use ($pagesByKeyword) {
            $keyword = $request->data()['textQuery'];
            $page = (int) str_replace("{$keyword}#", '', $request->data()['pageToken'] ?? "{$keyword}#0");
            $pages = $pagesByKeyword[$keyword] ?? [];

            return Http::response(array_filter([
                'places'        => $pages[$page] ?? [],
                'nextPageToken' => isset($pages[$page + 1]) ? "{$keyword}#" . ($page + 1) : null,
            ]));
        }]);
    }

    private function places(string $prefix, int $count): array
    {
        return array_map(fn (int $i) => $this->place("{$prefix}{$i}", 0.001 * $i), range(1, $count));
    }

    private function place(string $id, float $latOffset, float $lngOffset = 0, ?float $rating = null): array
    {
        return array_filter([
            'id'          => $id,
            'displayName' => ['text' => "Lugar {$id}"],
            'location'    => ['latitude' => self::LAT + $latOffset, 'longitude' => self::LNG + $lngOffset],
            'rating'      => $rating,
        ]);
    }
}
