<?php

namespace Tests\Feature\Qa;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Models\User;
use App\Services\Enrichment\Cnpj\CnpjLookup;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Prospecting\ReceitaProspecting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\UsesReceitaDb;
use Tests\TestCase;

class DiscoveryReceitaTest extends TestCase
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
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi', 'country' => 'BR']);
    }

    protected function tearDown(): void
    {
        $this->tearDownReceitaDb();
        parent::tearDown();
    }

    /** A MEI's registry name carries the owner's CPF: it must never reach the lead, its name or its messages. */
    public function test_the_cpf_in_a_mei_company_name_is_never_stored(): void
    {
        $this->receitaEstabelecimento('12345678000195', empresa: ['razao_social' => 'MARIA APARECIDA DOS REIS 02111904970'], mei: true);
        $this->receitaEstabelecimento('22333444000181', ['nome_fantasia' => 'LANCHES DA ANA 021.119.049-70'],
            ['razao_social' => '22.333.444 ANA DE SOUZA'], mei: true);

        $leads = app(ReceitaProspecting::class)->discover($this->search(), 10)->keyBy('cnpj');

        $this->assertSame('MARIA APARECIDA DOS REIS', $leads['12345678000195']->nome);
        $this->assertSame('LANCHES DA ANA', $leads['22333444000181']->nome);
        $data = app(CnpjLookup::class)->find('12345678000195');
        $this->assertSame('MARIA APARECIDA DOS REIS', $data['razao_social']);
        $this->assertSame('LANCHES DA ANA', app(CnpjLookup::class)->find('22333444000181')['nome_fantasia']);
    }

    public function test_the_city_of_a_registry_lead_keeps_its_capitals(): void
    {
        $this->receitaEstabelecimento('12345678000195', ['municipio' => 'sao jose dos campos'], mei: true);

        $lead = app(ReceitaProspecting::class)->discover($this->search(['municipio' => 'SÃO JOSÉ DOS CAMPOS']), 10)->sole();

        $this->assertSame('São José dos Campos', $lead->cidade);
        $this->assertSame('São José dos Campos', $lead->municipio());
    }

    public function test_an_accountants_phone_is_left_out_on_the_first_enrichment(): void
    {
        $this->receitaEstabelecimento('12345678000195', ['telefone1' => '47999998888', 'email' => 'fiscal@contabilidadeexemplo.com.br']);
        $lead = app(ReceitaProspecting::class)->discover($this->search(), 10)->sole();

        app(LeadEnrichmentService::class)->enrich($lead, free: true);

        $lead->refresh();
        $this->assertSame('contador', $lead->dossie['contato_receita_ignorado']);
        $this->assertSame(0, $lead->contacts()->where('valor_e164', '+5547999998888')->count());
        $this->assertSame(0, $lead->contact_confidence);
        $this->assertNull($lead->estrategia);
        $this->assertFalse($lead->hasProbableWhatsApp());
    }

    public function test_a_phone_shared_by_unrelated_companies_is_left_out_on_the_first_enrichment(): void
    {
        foreach (['12345678000195', '22333444000181', '33444555000181', '44555666000181', '55666777000181'] as $cnpj) {
            $this->receitaEstabelecimento($cnpj, ['telefone1' => '47999998888']);
        }
        $lead = app(ReceitaProspecting::class)->discover($this->search(), 1)->sole();

        app(LeadEnrichmentService::class)->enrich($lead, free: true);

        $this->assertSame('compartilhado', $lead->refresh()->dossie['contato_receita_ignorado']);
        $this->assertSame(0, $lead->contacts()->where('valor_e164', '+5547999998888')->count());
        $this->assertSame(0, $lead->contact_confidence);
    }

    public function test_a_number_the_owner_wrote_from_survives_the_accountant_cleanup(): void
    {
        $this->receitaEstabelecimento('12345678000195', ['telefone1' => '47999998888', 'email' => 'contador@exemplo.com.br']);
        $lead = app(ReceitaProspecting::class)->discover($this->search(), 10)->sole();
        $lead->contacts()->create(['empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => '47999998888',
            'valor_e164' => '+5547999998888', 'line_type' => 'mobile', 'origem' => 'cnpj_receita', 'origens' => ['cnpj_receita'],
            'confianca' => 100, 'dono_confirmado_em' => now()]);

        app(LeadEnrichmentService::class)->enrich($lead, free: true);

        $this->assertSame(1, $lead->contacts()->where('valor_e164', '+5547999998888')->count());
        $this->assertSame(100, $lead->refresh()->contact_confidence);
    }

    private function search(array $filters = []): ProspectingSearch
    {
        return ProspectingSearch::create([
            'empresa_id' => $this->empresa->id, 'descricao_empresa' => 'Veddi', 'tipo_cliente' => 'pizzarias', 'status' => 'processing', 'fonte' => 'receita',
            'latitude' => 0, 'longitude' => 0, 'radius_km' => 1,
            'filtros' => ['uf' => 'SC', 'municipio' => 'Brusque', 'cnaes' => ['9602501'], ...$filters],
        ]);
    }
}
