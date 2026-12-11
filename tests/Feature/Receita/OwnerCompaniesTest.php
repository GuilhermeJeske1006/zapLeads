<?php

namespace Tests\Feature\Receita;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Receita\OwnerCompanies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

class OwnerCompaniesTest extends TestCase
{
    use RefreshDatabase;
    use UsesReceitaDb;

    private const LEAD = '11222333000181';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google_places.key' => '', 'services.cnpj.providers' => ['receita']]);
        Http::preventStrayRequests();
        $this->setUpReceitaDb();
        $this->receitaImportada();
    }

    protected function tearDown(): void
    {
        $this->tearDownReceitaDb();
        parent::tearDown();
    }

    public function test_the_owners_other_companies_are_told_apart_from_namesakes(): void
    {
        $owner = ['nome' => 'MARIA APARECIDA DE SOUZA'];
        $this->receitaEstabelecimento(self::LEAD, ['telefone1' => '4732110000', 'email' => 'maria@studio.com'], socios: [$owner]);
        // Same e-mail, another city: confirmed.
        $this->receitaEstabelecimento('22333444000101', ['municipio' => 'itajai', 'numero' => '5', 'email' => 'maria@studio.com', 'telefone1' => '47999991111'], socios: [$owner]);
        // Her MEI in the same city: probable.
        $this->receitaEstabelecimento('33444555000102', ['numero' => '7', 'telefone1' => '47999992222'],
            ['razao_social' => '33.444.555 MARIA APARECIDA DE SOUZA', 'natureza_juridica' => '2135'], mei: true);
        // Only the name, far away: a namesake.
        $this->receitaEstabelecimento('44555666000103', ['municipio' => 'curitiba', 'uf' => 'PR', 'numero' => '9', 'telefone1' => '41999993333'], socios: [$owner]);
        // Same name, another age range: someone else.
        $this->receitaEstabelecimento('55666777000104', ['numero' => '11'], socios: [$owner + ['faixa_etaria' => 2]]);

        $result = app(OwnerCompanies::class)->related(self::LEAD);

        $this->assertSame(['22333444000101' => 'confirmada', '33444555000102' => 'provavel'], array_column($result['empresas'], 'confianca', 'cnpj'));
        $this->assertSame(1, $result['homonimos']);
    }

    public function test_enrichment_takes_the_owners_phone_and_leaves_the_accountants_out(): void
    {
        $owner = ['nome' => 'MARIA APARECIDA DE SOUZA'];
        $this->receitaEstabelecimento(self::LEAD, ['telefone1' => '47988880000'], socios: [$owner]);
        foreach (['66000000000101', '66000001000102', '66000002000103'] as $i => $client) {
            $this->receitaEstabelecimento($client, ['numero' => (string) (200 + $i), 'telefone1' => '47988880000'], socios: [['nome' => "CLIENTE {$i} DO CONTADOR"]]);
        }
        $this->receitaEstabelecimento('33444555000102', ['numero' => '7', 'telefone1' => '47999992222'],
            ['razao_social' => '33.444.555 MARIA APARECIDA DE SOUZA', 'natureza_juridica' => '2135'], mei: true);
        // Confirmed by the e-mail.
        $this->receitaEstabelecimento('77888999000105', ['numero' => '8', 'telefone1' => '47999994444', 'email' => 'maria@studio.com'], socios: [$owner]);
        DB::connection('receita')->table('atual.estabelecimentos')->where('cnpj', self::LEAD)->update(['email' => 'maria@studio.com']);

        $user = User::factory()->create();
        $empresa = Empresa::create(['user_id' => $user->id, 'nome' => 'Vendedor', 'slug' => 'vendedor', 'country' => 'BR']);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Maria', 'telefone' => '', 'source' => 'internet', 'cnpj' => self::LEAD, 'cnpj_match_metodo' => 'manual']);

        app(LeadEnrichmentService::class)->enrich($lead, free: true);
        $lead->refresh();

        $this->assertSame('compartilhado', $lead->dossie['contato_receita_ignorado']);
        $this->assertSame(
            ['+5547999992222' => ['cnpj_socio_provavel', false], '+5547999994444' => ['cnpj_socio', true]],
            $lead->contacts()->whereNotNull('valor_e164')->orderBy('valor_e164')->get()->mapWithKeys(fn ($c) => [$c->valor_e164 => [$c->origem, $c->is_primary]])->all(),
        );
        $this->assertSame(['77888999000105', '33444555000102'], array_column($lead->dossie['outras_empresas'], 'cnpj'));
    }
}
