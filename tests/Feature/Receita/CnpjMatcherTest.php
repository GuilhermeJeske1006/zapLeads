<?php

namespace Tests\Feature\Receita;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Services\Enrichment\CnpjMatcher;
use App\Services\Enrichment\LeadEnrichmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

class CnpjMatcherTest extends TestCase
{
    use RefreshDatabase;
    use UsesReceitaDb;

    private const BRUSQUE = 'R. João Bauer, 127 - Centro 1, Brusque - SC, 88350-101, Brasil';

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReceitaDb();
        $this->receitaImportada(['SC']);

        Http::preventStrayRequests();
        config(['services.google_places.key' => '']);
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
    }

    protected function tearDown(): void
    {
        $this->tearDownReceitaDb();

        parent::tearDown();
    }

    public function test_by_phone_registered_with_or_without_the_ninth_digit(): void
    {
        // Registered before the ninth digit: 47 9691-8841.
        $this->receitaEstabelecimento('22333444000181', ['telefone2' => '4796918841', 'nome_fantasia' => 'JULIA BRANDAO BEAUTY STUDIO'], ['razao_social' => '22.333.444 JULIA BRANDAO']);
        $this->receitaEstabelecimento('33444555000181', ['telefone1' => '4733551111', 'nome_fantasia' => 'MAISON CABELEIREIROS']);

        $mobile = $this->match(['nome' => 'Júlia Brandão Beauty Studio', 'cidade' => 'Brusque', 'telefone' => '+55 47 99691-8841']);
        $landline = $this->match(['nome' => 'Maison Cabeleireiros', 'telefone' => '(47) 3355-1111', 'endereco' => self::BRUSQUE]);
        // The same phone registered in another city under another name: an accountant's, probably.
        $elsewhere = $this->match(['nome' => 'Maison Cabeleireiros', 'telefone' => '(47) 3355-1111', 'endereco' => 'R. XV de Novembro, 10 - Centro, Blumenau - SC, 89010-000, Brasil']);

        $this->assertSame(['encontrado', 'telefone', '22333444000181', 100], [$mobile->status, $mobile->metodo, $mobile->cnpj, $mobile->score]);
        $this->assertSame('33444555000181', $landline->cnpj);
        $this->assertNotSame('encontrado', $elsewhere->status);
    }

    public function test_same_city_and_unique_phone_do_not_confirm_an_unrelated_company(): void
    {
        $this->receitaEstabelecimento('22333444000181', ['telefone1' => '4733551111'], ['razao_social' => 'CONTABILIDADE EXEMPLO LTDA']);
        $result = $this->match(['nome' => 'Maison Cabeleireiros', 'telefone' => '(47) 3355-1111', 'endereco' => self::BRUSQUE]);
        $this->assertNotSame('encontrado', $result->status);
        $this->assertNull($result->cnpj);
    }

    public function test_a_phone_shared_by_several_companies_needs_the_name(): void
    {
        // A salon's phone used by the professionals renting chairs there (or an accountant's).
        $this->receitaEstabelecimento('22333444000181', ['nome_fantasia' => 'WA CONCEPT HAIR', 'telefone1' => '4730441996']);
        $this->receitaEstabelecimento('33444555000181', ['telefone1' => '4730441996'], ['razao_social' => '33.444.555 ANA FLAVIA LIMA']);
        $this->receitaEstabelecimento('44555666000181', ['telefone1' => '4730441996'], ['razao_social' => '44.555.666 CARLA SOUZA']);

        $salon = $this->match(['nome' => 'W/A Concept Hair', 'cidade' => 'Brusque', 'telefone' => '+55 47 3044-1996']);
        $other = $this->match(['nome' => 'Studio Bella', 'telefone' => '+55 47 3044-1996']);

        $this->assertSame(['encontrado', '22333444000181'], [$salon->status, $salon->cnpj]);
        $this->assertNotSame('encontrado', $other->status);
    }

    public function test_by_the_cnpj_on_the_site_or_another_branch_in_the_leads_city(): void
    {
        $this->receitaEstabelecimento('22333444000181');
        $this->receitaEstabelecimento('33444555000181', ['municipio' => 'blumenau']);
        $this->receitaEstabelecimento('33444555000262', ['municipio' => 'brusque']);

        $same = $this->match(['nome' => 'Studio Bella', 'endereco' => self::BRUSQUE, 'cnpj_site' => '22333444000181']);
        $branch = $this->match(['nome' => 'Rede Bella', 'endereco' => self::BRUSQUE, 'cnpj_site' => '33.444.555/0001-81']);

        $this->assertSame(['encontrado', 'site', '22333444000181'], [$same->status, $same->metodo, $same->cnpj]);
        $this->assertSame(['encontrado', 'site', '33444555000262', 90], [$branch->status, $branch->metodo, $branch->cnpj, $branch->score]);
    }

    public function test_outside_the_imported_states_only_the_site_counts_through_brasilapi(): void
    {
        $this->receitaEstabelecimento('22333444000181', ['nome_fantasia' => 'STUDIO BELLA', 'telefone1' => '8132221100']);
        Http::fake(['brasilapi.com.br/api/cnpj/v1/44555666000181' => Http::response([
            'razao_social' => 'STUDIO BELLA RECIFE LTDA', 'descricao_situacao_cadastral' => 'ATIVA', 'uf' => 'PE', 'municipio' => 'RECIFE',
        ])]);
        $recife = 'R. do Futuro, 971 - Jaqueira, Recife - PE, 50050-290, Brasil';

        $bySite = $this->match(['nome' => 'Studio Bella', 'endereco' => $recife, 'cnpj_site' => '44555666000181']);
        $noSite = $this->match(['nome' => 'Studio Bella', 'endereco' => $recife, 'telefone' => '+55 81 3222-1100']);

        $this->assertSame(['encontrado', 'site', '44555666000181'], [$bySite->status, $bySite->metodo, $bySite->cnpj]);
        $this->assertSame('nao_encontrado', $noSite->status, 'PE is not in the copy: no phone or name search there');
    }

    public function test_a_broken_copy_still_confirms_the_site_cnpj_through_brasilapi(): void
    {
        DB::connection('receita')->statement('DROP SCHEMA atual CASCADE');
        Http::fake(['brasilapi.com.br/api/cnpj/v1/22333444000181' => Http::response([
            'razao_social' => 'STUDIO BELLA LTDA', 'descricao_situacao_cadastral' => 'ATIVA', 'uf' => 'SC', 'municipio' => 'BRUSQUE',
        ])]);

        $result = $this->match(['nome' => 'Studio Bella', 'endereco' => self::BRUSQUE, 'telefone' => '+55 47 99999-0000', 'cnpj_site' => '22333444000181']);

        $this->assertSame(['encontrado', 'site'], [$result->status, $result->metodo]);
    }

    public function test_by_name_and_address(): void
    {
        $this->receitaEstabelecimento('22333444000181',
            ['nome_fantasia' => 'MAISON CABELEIREIROS', 'logradouro' => 'RUA JOAO BAUER', 'numero' => '127', 'cep' => '88350101'],
            ['razao_social' => 'MAISON CABELEIREIROS PROFISSIONAIS LTDA'],
        );
        $this->receitaEstabelecimento('33444555000181', ['nome_fantasia' => 'STUDIO BELLA', 'logradouro' => 'RUA JOAO BAUER', 'numero' => '127', 'cep' => '88350101']);

        $result = $this->match(['nome' => 'Maison Cabeleireiros e Estética', 'endereco' => self::BRUSQUE]);

        $this->assertSame(['encontrado', 'nome', '22333444000181'], [$result->status, $result->metodo, $result->cnpj]);
        $this->assertGreaterThanOrEqual(70, $result->score);
    }

    public function test_two_namesakes_in_the_city_are_left_for_the_user(): void
    {
        $this->receitaEstabelecimento('22333444000181', [], ['razao_social' => '22.333.444 MARCOS PEREIRA']);
        $this->receitaEstabelecimento('33444555000181', ['logradouro' => 'RUA AZAMBUJA', 'numero' => '50'], ['razao_social' => 'MARCOS PEREIRA 03288979144']);

        $result = $this->match(['nome' => 'Marcos Pereira', 'endereco' => 'Av. Beira Rio, 1000 - Centro, Brusque - SC, 88350-000, Brasil']);

        $this->assertSame('ambiguo', $result->status);
        $this->assertNull($result->cnpj);
        $this->assertEqualsCanonicalizing(['22333444000181', '33444555000181'], array_column($result->candidatos, 'cnpj'));
        $this->assertSame(['cnpj', 'nome_fantasia', 'razao_social', 'endereco', 'municipio', 'uf', 'score', 'evidencias'], array_keys($result->candidatos[0]));
    }

    public function test_branches_of_the_same_company_are_not_rivals(): void
    {
        $this->receitaEstabelecimento('22333444000181', ['nome_fantasia' => 'BARBEARIA NAVAJO', 'logradouro' => 'RUA JOAO BAUER', 'numero' => '127', 'cep' => '88350101']);
        $this->receitaEstabelecimento('22333444000262', ['nome_fantasia' => 'BARBEARIA NAVAJO', 'logradouro' => 'RUA JOAO BAUER', 'numero' => '400', 'cep' => '88350101']);

        $result = $this->match(['nome' => 'Barbearia Navajo', 'endereco' => self::BRUSQUE]);

        $this->assertSame(['encontrado', '22333444000181'], [$result->status, $result->cnpj], 'the branch at the same door');
    }

    public function test_nothing_close_enough(): void
    {
        $this->receitaEstabelecimento('22333444000181', ['nome_fantasia' => 'AUTO MECANICA BOLDA']);

        $this->assertSame('nao_encontrado', $this->match(['nome' => 'Studio Bella', 'endereco' => self::BRUSQUE])->status);
        $this->assertSame('nao_encontrado', $this->match(['nome' => 'Studio Bella'])->status, 'no address: no name search');
    }

    public function test_the_pipeline_stores_the_match_and_reads_the_company_from_the_copy(): void
    {
        $this->receitaEstabelecimento('22333444000181', ['telefone1' => '47999990000'],
            ['razao_social' => 'STUDIO BELLA LTDA', 'porte' => '01'],
            [['nome' => 'MARIA DE SOUZA', 'qualificacao' => 49]],
            mei: false,
        );
        $lead = $this->lead(['nome' => 'Studio Bella', 'telefone' => '+55 47 99999-0000', 'endereco' => self::BRUSQUE]);

        app(LeadEnrichmentService::class)->enrich($lead);

        $lead->refresh();
        $this->assertSame(['22333444000181', 'encontrado', 'telefone', 100], [$lead->cnpj, $lead->cnpj_match_status, $lead->cnpj_match_metodo, $lead->cnpj_match_score]);
        $this->assertSame(['STUDIO BELLA LTDA', 'ME', 'Maria de Souza', 'Sócio-Administrador'], [$lead->razao_social, $lead->porte, $lead->decisor_nome, $lead->decisor_cargo]);
        Http::assertNothingSent();
    }

    public function test_an_ambiguous_lead_keeps_its_candidates_and_a_manual_choice_is_kept(): void
    {
        $this->receitaEstabelecimento('22333444000181', [], ['razao_social' => '22.333.444 MARCOS PEREIRA']);
        $this->receitaEstabelecimento('33444555000181', [], ['razao_social' => 'MARCOS PEREIRA 03288979144']);
        $ambiguous = $this->lead(['nome' => 'Marcos Pereira', 'endereco' => self::BRUSQUE]);
        $chosen = $this->lead(['nome' => 'Marcos Pereira', 'endereco' => self::BRUSQUE, 'cnpj' => '33444555000181', 'cnpj_match_metodo' => 'manual', 'cnpj_match_status' => 'encontrado']);

        app(LeadEnrichmentService::class)->enrich($ambiguous);
        app(LeadEnrichmentService::class)->enrich($chosen);

        $this->assertSame('ambiguo', $ambiguous->fresh()->cnpj_match_status);
        $this->assertCount(2, $ambiguous->fresh()->cnpj_candidatos);
        $this->assertNull($ambiguous->fresh()->cnpj);
        $this->assertSame(['33444555000181', 'manual'], [$chosen->fresh()->cnpj, $chosen->fresh()->cnpj_match_metodo]);
    }

    private function match(array $attributes): \App\Services\Enrichment\CnpjMatchResult
    {
        return app(CnpjMatcher::class)->match($this->lead($attributes));
    }

    private function lead(array $attributes): Lead
    {
        return Lead::create(['empresa_id' => $this->empresa->id, 'telefone' => '', 'cidade' => 'Guabiruba', ...$attributes]);
    }
}
