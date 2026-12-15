<?php

namespace Tests\Feature;

use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Models\User;
use App\Services\AIService;
use App\Services\Places\OvertureImporter;
use App\Services\Places\PlacesDatabase;
use App\Services\Prospecting\ProspectingService;
use App\Services\Prospecting\Providers\OvertureProvider;
use App\Support\Endereco;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class OverturePlacesTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = -27.1;
    private const LNG = -48.9;

    private const RELEASE = '2026-11-18.0';

    private string $dir;
    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/places-test-' . uniqid();
        File::makeDirectory($this->dir);
        config(['places.provider' => 'overture', 'places.database' => "{$this->dir}/places.sqlite", 'places.ufs' => ['SC'], 'places.release' => self::RELEASE]);
        Bus::fake();
        Http::preventStrayRequests();
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Embalagens SC', 'cidade' => 'Brusque']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_import_keeps_a_mobile_first_a_real_site_and_a_readable_address(): void
    {
        $this->import([
            $this->line('a', 'Padaria São José Ltda', 'bakery', [
                'phones'   => ['+554733221100', '+5547999998888'],
                'websites' => ['https://www.facebook.com/padaria', 'https://padariasj.com.br'],
                'rua' => 'Rua das Flores, 10', 'cep' => '88350000',
            ]),
        ]);

        $place = $this->search('bakery')[0];

        $this->assertSame('+5547999998888', $place['phone']);
        $this->assertSame('https://padariasj.com.br', $place['website']);
        $this->assertSame('Rua das Flores, 10, Brusque - SC, 88350-000', $place['address']);
        $address = Endereco::parse($place['address']);
        $this->assertSame(['Brusque', 'SC', '88350000', '10'], [$address->municipio, $address->uf, $address->cep, $address->numero]);
    }

    public function test_finds_by_category_alternate_and_name_inside_the_circle_with_enough_confidence(): void
    {
        $this->import([
            $this->line('main', 'Pão Quente', 'bakery'),
            $this->line('alt', 'Café da Praça', 'cafe', ['alternativas' => ['bakery']]),
            $this->line('name', 'Padaria Central', 'grocery_store'),
            $this->line('unsure', 'Padaria Fantasma', 'bakery', ['confidence' => 0.2]),
            // In the corner of the 5 km box, ~6 km from the centre.
            $this->line('corner', 'Padaria Longe', 'bakery', ['lat' => self::LAT + 0.04, 'lng' => self::LNG + 0.045]),
        ]);

        $this->assertEqualsCanonicalizing(['main', 'alt'], array_column($this->search('bakery'), 'external_id'));
        $this->assertSame(['name'], array_column($this->search('nome:padaria'), 'external_id'));
        $this->assertEqualsCanonicalizing(['name', 'main'], array_column($this->search('nome:padaria|quente'), 'external_id'));
        $this->assertSame([], $this->search('nome:pao')); // too short to be a name word
        $this->assertSame(['bakery' => 1, 'cafe' => 1, 'grocery_store' => 1], app(PlacesDatabase::class)->categoriesNear(self::LAT, self::LNG, 5000));
    }

    public function test_pages_and_ranks_mobiles_and_near_places_first(): void
    {
        $lines = [$this->line('fixed', 'Fixo', 'bakery', ['phones' => ['+554733221100']]), $this->line('nophone', 'Sem fone', 'bakery', ['phones' => [], 'websites' => ['https://x.com.br']])];
        foreach (range(1, 20) as $i) {
            $lines[] = $this->line("m{$i}", "Padaria {$i}", 'bakery', ['lat' => self::LAT + 0.001 * $i, 'phones' => ['+55479' . (90000000 + $i)]]);
        }
        $this->import($lines);

        $provider = app(OvertureProvider::class);
        $first = $provider->nearbySearch(self::LAT, self::LNG, 5000, 'bakery');
        $second = $provider->nearbySearch(self::LAT, self::LNG, 5000, 'bakery', $first['next_page_token']);

        $this->assertSame('m1', $first['places'][0]['external_id']);
        $this->assertCount(20, $first['places']);
        $this->assertSame(['fixed', 'nophone'], array_column($second['places'], 'external_id'));
        $this->assertNull($second['next_page_token']);
    }

    public function test_a_server_without_the_file_downloads_the_published_copy(): void
    {
        Storage::fake('places-remote');
        config(['places.disk' => 'places-remote']);
        $local = "{$this->dir}/places.sqlite";

        $this->import([$this->line('a', 'Padaria', 'bakery')]);
        Storage::disk('places-remote')->assertExists(['places/places.sqlite', 'places/places.sqlite.versao']);

        // A new replica: nothing on its disk.
        File::delete([$local, "{$local}.versao"]);

        $this->assertTrue(app(PlacesDatabase::class)->exists());
        $this->assertSame(['a'], array_column($this->search('bakery'), 'external_id'));
        $this->assertFileExists($local);
        $this->assertSame([], glob("{$this->dir}/*.baixando"));
    }

    public function test_a_newer_published_copy_replaces_the_local_one_after_a_while(): void
    {
        Storage::fake('places-remote');
        config(['places.disk' => 'places-remote']);
        $local = "{$this->dir}/places.sqlite";

        $this->import([$this->line('old', 'Padaria', 'bakery')]);
        File::copy($local, "{$local}.antigo");
        $this->import([$this->line('new', 'Padaria Nova', 'bakery')]);

        // This server still has the earlier file and its marker.
        File::move("{$local}.antigo", $local);
        File::put("{$local}.versao", 'earlier');
        $this->assertSame(['old'], array_column($this->search('bakery'), 'external_id'));

        touch("{$local}.versao", time() - 7200);
        $this->assertSame(['new'], array_column($this->search('bakery'), 'external_id'));
    }

    public function test_an_empty_export_keeps_the_data_in_use(): void
    {
        $this->import([$this->line('a', 'Padaria', 'bakery')]);
        file_put_contents("{$this->dir}/vazio.ndjson", '');

        $this->artisan('places:import', ['--arquivo' => "{$this->dir}/vazio.ndjson"])->assertFailed();

        $this->assertSame(['a'], array_column($this->search('bakery'), 'external_id'));
        $this->assertSame([], glob("{$this->dir}/*.novo"));
    }

    public function test_import_runs_duckdb_once_per_release_and_area(): void
    {
        $line = json_encode($this->line('a', 'Padaria', 'bakery'));
        Process::fake(function ($process) use ($line) {
            preg_match("/TO '([^']+)'/", (string) $process->input, $m);
            file_put_contents($m[1], $line . "\n");

            return Process::result();
        });

        $this->artisan('places:import')->assertSuccessful();
        $this->artisan('places:import')->assertSuccessful();

        Process::assertRanTimes(fn () => true, 1);
        Process::assertRan(fn ($process) => str_contains((string) $process->input, self::RELEASE)
            && str_contains((string) $process->input, "addresses[1].region IN ('BR-SC', 'SC')"));
        $this->assertSame('1', app(PlacesDatabase::class)->meta('total'));
        $this->assertTrue(app(OvertureImporter::class)->isCurrent(self::RELEASE));
        config(['places.ufs' => ['PR', 'SC']]);
        $this->assertFalse(app(OvertureImporter::class)->isCurrent(self::RELEASE));
    }

    public function test_invalid_state_codes_never_reach_the_duckdb_script(): void
    {
        config(['places.ufs' => ["SC'); DROP"]]);

        $this->expectException(\InvalidArgumentException::class);
        app(OvertureImporter::class)->sql(self::RELEASE, '/tmp/x');
    }

    public function test_search_uses_the_chosen_categories_and_costs_nothing_in_places(): void
    {
        $this->import([
            $this->line('a', 'Pão Quente', 'bakery', ['phones' => ['+5547999990001']]),
            $this->line('b', 'Doce Mel', 'dessert_shop', ['phones' => ['+5547999990002']]),
            // Same number as "a": one conversation.
            $this->line('c', 'Pão Quente 2', 'bakery', ['phones' => ['+5547999990001']]),
            $this->line('d', 'Oficina do Zé', 'auto_repair', ['phones' => ['+5547999990003']]),
        ]);
        $this->categories(['bakery', 'dessert_shop']);

        $search = $this->runSearch();

        $this->assertSame('done', $search->status);
        $this->assertSame(2, $search->results_count);
        $this->assertEqualsCanonicalizing(['a', 'b'], Lead::pluck('external_id')->all());
        $this->assertSame(['overture'], Lead::distinct()->pluck('external_source')->all());
        $this->assertSame(0, ApiUsage::count());
        Http::assertNothingSent();
    }

    public function test_without_an_ai_answer_searches_by_the_words_of_the_ideal_customer(): void
    {
        $this->import([$this->line('a', 'Padaria Central', 'grocery_store')]);
        $this->categories([]);

        $this->runSearch('Padarias');

        $this->assertSame(['a'], Lead::pluck('external_id')->all());
    }

    public function test_a_number_already_known_updates_that_lead_instead_of_creating_one(): void
    {
        $lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Padaria Central', 'telefone' => '(47) 99999-0001', 'source' => 'internet',
            'external_source' => 'google_places', 'external_id' => 'ChIJx', 'status' => 'descartado',
        ]);
        $this->import([$this->line('a', 'Pão Quente', 'bakery', ['phones' => ['+5547999990001']])]);
        $this->categories(['bakery']);

        $search = $this->runSearch();

        $lead->refresh();
        $this->assertSame(1, Lead::count());
        $this->assertSame(['Padaria Central', 'google_places', 'ChIJx', 'descartado'], [$lead->nome, $lead->external_source, $lead->external_id, $lead->status]);
        $this->assertSame($search->id, $lead->prospecting_search_id);
    }

    public function test_search_says_why_when_there_is_no_copy_or_no_data_there_without_calling_the_ai(): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldNotReceive('escolherCategoriasLocais');
        $this->app->instance(AIService::class, $ai);

        $this->assertSame('messages.search_error_places_not_imported', $this->runSearch()->error);

        $this->import([$this->line('far', 'Padaria', 'bakery', ['lat' => -23.5, 'lng' => -46.6])]);

        $this->assertSame('messages.search_error_places_no_coverage', $this->runSearch()->error);
    }

    public function test_enrichment_of_an_overture_lead_never_calls_google(): void
    {
        config(['services.google_places.key' => 'places-key', 'services.cnpj.providers' => [], 'services.enrichment.web_research' => false, 'twilio.lookup_enabled' => false]);
        $this->categories([]);
        $lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Pão Quente', 'telefone' => '+5547999990001', 'source' => 'internet',
            'external_source' => 'overture', 'external_id' => 'a',
        ]);

        app(\App\Services\Enrichment\LeadEnrichmentService::class)->enrich($lead);

        Http::assertNothingSent();
        $this->assertSame([['overture', 'Overture Maps']], $lead->contacts()->get()->map(fn ($c) => [$c->origem, $c->evidencia])->all());
        $this->assertSame('partial', $lead->fresh()->enrichment_status);
    }

    private function import(array $lines): void
    {
        $file = "{$this->dir}/export.ndjson";
        file_put_contents($file, implode("\n", array_map('json_encode', $lines)) . "\n");

        $this->artisan('places:import', ['--arquivo' => $file])->assertSuccessful();
    }

    private function line(string $id, string $nome, string $categoria, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'nome' => $nome, 'categoria' => $categoria, 'alternativas' => null, 'lat' => self::LAT, 'lng' => self::LNG,
            'confidence' => 0.9, 'phones' => ['+5547999998888'], 'websites' => null, 'rua' => null, 'cidade' => 'Brusque', 'regiao' => 'BR-SC', 'cep' => null,
        ];
    }

    private function search(string $term): array
    {
        return app(OvertureProvider::class)->nearbySearch(self::LAT, self::LNG, 5000, $term)['places'];
    }

    private function categories(array $chosen): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('escolherCategoriasLocais')->andReturn(['categorias' => $chosen, 'nomes' => []]);
        $ai->shouldReceive('avaliarLeads')->andReturn([]);
        $this->app->instance(AIService::class, $ai);
    }

    private function runSearch(string $tipoCliente = 'Padarias'): ProspectingSearch
    {
        $search = ProspectingSearch::create([
            'empresa_id' => $this->empresa->id, 'descricao_empresa' => 'Fornecedor de embalagens', 'tipo_cliente' => $tipoCliente,
            'latitude' => self::LAT, 'longitude' => self::LNG, 'radius_km' => 5, 'keywords' => [], 'status' => 'queued',
        ]);

        return app(ProspectingService::class)->run($search, 60, self::LAT, self::LNG, 'Brusque - SC, Brasil');
    }
}
