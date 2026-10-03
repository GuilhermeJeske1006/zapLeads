<?php

namespace Tests\Feature\Enrichment;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Services\Enrichment\LeadEnrichmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CnpjStepTest extends TestCase
{
    use RefreshDatabase;

    private const CNPJ = '11222333000181';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google_places.key' => '']);
        Http::preventStrayRequests();
    }

    public function test_decision_maker_is_the_managing_partner(): void
    {
        Http::fake(['brasilapi.com.br/api/cnpj/v1/' . self::CNPJ => Http::response($this->receita())]);
        $lead = $this->lead();

        app(LeadEnrichmentService::class)->enrich($lead);

        $lead->refresh();
        $this->assertSame('Maria de Souza', $lead->decisor_nome);
        $this->assertSame('Sócio-Administrador', $lead->decisor_cargo);
        $this->assertSame('ME', $lead->porte);
        $this->assertSame('ATIVA', $lead->situacao_cadastral);
        $this->assertSame('2015-03-10', $lead->data_abertura->toDateString());
        $this->assertSame('9602-5/01 - Cabeleireiros, manicure e pedicure', $lead->dossie['cnae']);

        // ME: the registry mobile is probably the owner's. Registry 30 + mobile 15.
        $mobile = $lead->contacts()->where('valor_e164', '+5547999990000')->sole();
        $this->assertSame([45, true, 'cnpj_receita'], [$mobile->confianca, $mobile->provavel_decisor, $mobile->origem]);
        $this->assertSame('contato@studiobella.com.br', $lead->email);
    }

    public function test_single_partner_or_mei_owner_is_the_decision_maker(): void
    {
        Http::fake(['brasilapi.com.br/*' => Http::sequence()
            ->push($this->receita(['qsa' => [['nome_socio' => 'JOÃO DOS SANTOS', 'codigo_qualificacao_socio' => 22, 'qualificacao_socio' => 'Sócio']]]))
            ->push($this->receita(['qsa' => [], 'opcao_pelo_mei' => true, 'razao_social' => '45.678.901 ANA PAULA DA SILVA'])),
        ]);

        app(LeadEnrichmentService::class)->enrich($single = $this->lead());
        app(LeadEnrichmentService::class)->enrich($mei = $this->lead('45678901000102'));

        $this->assertSame('João dos Santos', $single->fresh()->decisor_nome);
        $this->assertSame(['Ana Paula da Silva', 'Titular (MEI)', 'MEI'], [$mei->fresh()->decisor_nome, $mei->fresh()->decisor_cargo, $mei->fresh()->porte]);
    }

    public function test_partners_are_stored_without_the_cpf(): void
    {
        Http::fake(['brasilapi.com.br/api/cnpj/v1/' . self::CNPJ => Http::response($this->receita([
            'codigo_natureza_juridica' => 2062,
            'qsa' => [
                ['nome_socio' => 'MARIA DE SOUZA', 'codigo_qualificacao_socio' => 49, 'qualificacao_socio' => 'Sócio-Administrador',
                 'identificador_de_socio' => 2, 'codigo_faixa_etaria' => 5, 'data_entrada_sociedade' => '2015-03-10', 'cnpj_cpf_do_socio' => '***240659**'],
                ['nome_socio' => 'HOLDING BELLA LTDA', 'codigo_qualificacao_socio' => 22, 'qualificacao_socio' => 'Sócio',
                 'identificador_de_socio' => 1, 'cnpj_cpf_do_socio' => '11222333000181'],
            ],
        ]))]);
        $lead = $this->lead();

        app(LeadEnrichmentService::class)->enrich($lead);
        app(LeadEnrichmentService::class)->enrich($lead->fresh()); // a second run replaces, never duplicates

        $socios = $lead->socios()->orderBy('nome')->get();
        $this->assertSame(['HOLDING BELLA LTDA', 'MARIA DE SOUZA'], $socios->pluck('nome')->all());
        $maria = $socios->last();
        $this->assertSame(['pf', 49, 'Sócio-Administrador', 5, '2015-03-10', 'cnpj_receita', $lead->empresa_id],
            [$maria->tipo, $maria->qualificacao_codigo, $maria->qualificacao, $maria->faixa_etaria, $maria->data_entrada->toDateString(), $maria->origem, $maria->empresa_id]);
        $this->assertSame('pj', $socios->first()->tipo);
        $this->assertSame(['2062', false], [$lead->fresh()->natureza_juridica, $lead->fresh()->is_mei]);

        $stored = json_encode(DB::table('lead_socios')->get());
        $this->assertStringNotContainsString('***240659**', $stored);
        $this->assertStringNotContainsString('cpf', $stored);
    }

    public function test_a_holding_company_is_not_the_decision_maker_and_a_mei_phone_is_the_owners(): void
    {
        Http::fake(['brasilapi.com.br/*' => Http::sequence()
            ->push($this->receita(['qsa' => [['nome_socio' => 'HOLDING BELLA LTDA', 'codigo_qualificacao_socio' => 22, 'qualificacao_socio' => 'Sócio', 'identificador_de_socio' => 1]]]))
            ->push($this->receita(['qsa' => [], 'opcao_pelo_mei' => true, 'razao_social' => '45.678.901 ANA PAULA DA SILVA'])),
        ]);

        app(LeadEnrichmentService::class)->enrich($holding = $this->lead());
        app(LeadEnrichmentService::class)->enrich($mei = $this->lead('45678901000102'));

        $this->assertNull($holding->fresh()->decisor_nome);
        $this->assertTrue($mei->fresh()->is_mei);
        $phone = $mei->contacts()->where('valor_e164', '+5547999990000')->sole();
        $this->assertSame(['cnpj_receita_mei', true, ['cnpj_receita_mei']], [$phone->origem, $phone->provavel_decisor, $phone->origens]);
    }

    public function test_registry_contacts_that_look_like_the_accountants_are_left_out(): void
    {
        Http::fake(['brasilapi.com.br/*' => Http::sequence()
            ->push($this->receita(['email' => 'CONTABILIDADE@WECONTA.COM']))
            ->push($this->receita(['ddd_telefone_1' => '4998400800']))
            ->push($this->receita(['ddd_telefone_1' => '4998400800', 'opcao_pelo_mei' => true, 'qsa' => []])),
        ]);
        $accountant = $this->lead();
        $accountant->update(['telefone' => '(47) 3212-5589']);
        // An earlier run had taken the accountant's mobile as the lead's WhatsApp over Google's landline.
        $accountant->contacts()->create([
            'empresa_id' => $accountant->empresa_id, 'tipo' => 'telefone', 'valor' => '(47) 3212-5589', 'valor_e164' => '+554732125589',
            'line_type' => 'fixed', 'origem' => 'google_places', 'origens' => ['google_places'], 'confianca' => 25,
        ]);
        $accountant->contacts()->create([
            'empresa_id' => $accountant->empresa_id, 'tipo' => 'telefone', 'valor' => '4799990000', 'valor_e164' => '+5547999990000',
            'line_type' => 'mobile', 'origem' => 'cnpj_receita', 'origens' => ['cnpj_receita'], 'confianca' => 45, 'is_primary' => true,
        ]);
        $accountant->update(['telefone' => '4799990000', 'email' => 'contabilidade@weconta.com']);
        $otherArea = $this->lead('22333444000181');
        $otherArea->update(['telefone' => '(47) 3212-5589']);
        $mei = $this->lead('45678901000102');
        $mei->update(['telefone' => '(47) 3212-5589']);

        app(LeadEnrichmentService::class)->enrich($accountant);
        app(LeadEnrichmentService::class)->enrich($otherArea);
        app(LeadEnrichmentService::class)->enrich($mei);

        $accountant->refresh();
        $this->assertSame(['contador', null], [$accountant->dossie['contato_receita_ignorado'], $accountant->email]);
        $this->assertFalse($accountant->contacts()->where('origem', 'cnpj_receita')->exists());
        $this->assertSame('+554732125589', $accountant->telefone_e164, 'back to the Google number');

        $this->assertSame('outra_regiao', $otherArea->fresh()->dossie['contato_receita_ignorado']);
        $this->assertFalse($otherArea->contacts()->where('valor_e164', '+5549998400800')->exists());

        // A MEI's owner may well have a mobile from another area code.
        $this->assertTrue($mei->contacts()->where('valor_e164', '+5549998400800')->exists());
        $this->assertArrayNotHasKey('contato_receita_ignorado', $mei->fresh()->dossie);
    }

    public function test_inactive_company_is_discarded(): void
    {
        Http::fake(['brasilapi.com.br/*' => Http::response($this->receita(['descricao_situacao_cadastral' => 'BAIXADA']))]);
        $lead = $this->lead();

        app(LeadEnrichmentService::class)->enrich($lead);

        $lead->refresh();
        $this->assertSame('descartado', $lead->status);
        $this->assertSame('cnpj_baixada', $lead->dossie['descartado']);
        $this->assertSame(0, $lead->contacts()->count());
    }

    public function test_falls_back_to_the_next_provider_and_caches_the_answer(): void
    {
        Http::fake([
            'brasilapi.com.br/*' => Http::response('', 503),
            'minhareceita.org/*' => Http::response($this->receita()),
        ]);

        app(LeadEnrichmentService::class)->enrich($this->lead());
        app(LeadEnrichmentService::class)->enrich($second = $this->lead());

        $this->assertSame('Maria de Souza', $second->fresh()->decisor_nome);
        Http::assertSentCount(2); // BrasilAPI failed, Minha Receita answered; the second lead used the cache
    }

    private function receita(array $overrides = []): array
    {
        return [
            'cnpj'                         => self::CNPJ,
            'razao_social'                 => 'STUDIO BELLA LTDA',
            'nome_fantasia'                => 'STUDIO BELLA',
            'porte'                        => 'MICRO EMPRESA',
            'opcao_pelo_mei'               => false,
            'descricao_situacao_cadastral' => 'ATIVA',
            'data_inicio_atividade'        => '2015-03-10',
            'cnae_fiscal'                  => '9602-5/01',
            'cnae_fiscal_descricao'        => 'Cabeleireiros, manicure e pedicure',
            'ddd_telefone_1'               => '4799990000',
            'ddd_telefone_2'               => '',
            'email'                        => 'CONTATO@STUDIOBELLA.COM.BR',
            'qsa'                          => [
                ['nome_socio' => 'JOAO DA SILVA', 'codigo_qualificacao_socio' => 22, 'qualificacao_socio' => 'Sócio'],
                ['nome_socio' => 'MARIA DE SOUZA', 'codigo_qualificacao_socio' => 49, 'qualificacao_socio' => 'Sócio-Administrador'],
            ],
            ...$overrides,
        ];
    }

    private function lead(string $cnpj = self::CNPJ): Lead
    {
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);

        return Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => '', 'cnpj' => $cnpj]);
    }
}
