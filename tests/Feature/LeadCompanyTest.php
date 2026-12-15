<?php

namespace Tests\Feature;

use App\Jobs\EnrichLeadJob;
use App\Livewire\Leads\LeadDossier;
use App\Livewire\Leads\LeadsTable;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Services\AIService;
use App\Services\Enrichment\LeadEnrichmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

/** The lead's company on screen: CNPJ, partners, and the choice among candidates. */
class LeadCompanyTest extends TestCase
{
    use RefreshDatabase;

    private const CANDIDATOS = [
        ['cnpj' => '22333444000181', 'nome_fantasia' => null, 'razao_social' => '22.333.444 MARCOS PEREIRA', 'endereco' => 'RUA EXEMPLO, 100 - CENTRO',
         'municipio' => 'brusque', 'uf' => 'SC', 'score' => 60, 'evidencias' => []],
        ['cnpj' => '33444555000181', 'nome_fantasia' => 'MP PERSONAL', 'razao_social' => 'MARCOS PEREIRA 03288979144', 'endereco' => 'RUA AZAMBUJA, 50 - CENTRO',
         'municipio' => 'brusque', 'uf' => 'SC', 'score' => 58, 'evidencias' => ['rua']],
    ];

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
    }

    public function test_an_ambiguous_lead_shows_its_candidates_and_the_choice_reads_that_company(): void
    {
        Queue::fake();
        $lead = $this->lead(['cnpj_match_status' => 'ambiguo', 'cnpj_candidatos' => self::CANDIDATOS]);

        Livewire::test(LeadDossier::class, ['empresa' => $this->empresa])
            ->dispatch('open-lead-dossier', id: $lead->id)
            ->assertSee(__('messages.cnpj_ambiguous'))
            ->assertSee('MP PERSONAL')
            ->assertSee('33.444.555/0001-81')
            ->assertSee(__('messages.cnpj_evidence_rua'))
            ->call('escolherEmpresa', '99999999000191')   // not a candidate: ignored
            ->call('escolherEmpresa', '33444555000181');

        $lead->refresh();
        $this->assertSame(['33444555000181', 'encontrado', 'manual', null], [$lead->cnpj, $lead->cnpj_match_status, $lead->cnpj_match_metodo, $lead->cnpj_candidatos]);
        Queue::assertPushed(EnrichLeadJob::class, fn (EnrichLeadJob $job) => $job->leadId === $lead->id && $job->companyOnly);
        Queue::assertPushed(EnrichLeadJob::class, 1);
    }

    public function test_none_of_the_candidates(): void
    {
        Queue::fake();
        $lead = $this->lead(['cnpj_match_status' => 'ambiguo', 'cnpj_candidatos' => self::CANDIDATOS]);

        Livewire::test(LeadDossier::class, ['empresa' => $this->empresa])
            ->dispatch('open-lead-dossier', id: $lead->id)
            ->call('nenhumaEmpresa')
            ->assertSee(__('messages.cnpj_not_found'));

        $this->assertSame([null, 'nao_encontrado', 'manual'], [$lead->fresh()->cnpj, $lead->fresh()->cnpj_match_status, $lead->fresh()->cnpj_match_metodo]);
        Queue::assertNothingPushed();
    }

    public function test_the_choice_reads_only_the_registry_and_the_contacts(): void
    {
        config(['places.provider' => 'google', 'services.google_places.key' => 'places-key', 'services.cnpj.providers' => ['brasilapi']]);
        Http::preventStrayRequests();
        Http::fake(['brasilapi.com.br/api/cnpj/v1/33444555000181' => Http::response([
            'razao_social' => 'MARCOS PEREIRA 03288979144', 'descricao_situacao_cadastral' => 'ATIVA', 'opcao_pelo_mei' => true,
            'ddd_telefone_1' => '4799887766', 'qsa' => [], 'uf' => 'SC', 'municipio' => 'BRUSQUE',
        ])]);
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldNotReceive('avaliarLeads'));
        $lead = $this->lead([
            'cnpj_match_status' => 'ambiguo', 'cnpj_candidatos' => self::CANDIDATOS, 'decisor_nome' => 'Outro Dono',
            'external_source' => 'google_places', 'external_id' => 'ChIJmarcos', 'website' => 'https://mp.com.br',
        ]);

        app(LeadEnrichmentService::class)->chooseCompany($lead, '33444555000181');   // the queue runs it right away in tests

        $lead->refresh();
        $this->assertSame(['MARCOS PEREIRA 03288979144', 'MEI', 'Marcos Pereira', 'partial'], [$lead->razao_social, $lead->porte, $lead->decisor_nome, $lead->enrichment_status]);
        $this->assertSame('cnpj_receita_mei', $lead->contacts()->where('valor_e164', '+5547999887766')->sole()->origem);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'googleapis') || str_contains($request->url(), 'mp.com.br'));
    }

    public function test_a_confirmed_owner_shows_in_the_dossier(): void
    {
        $lead = $this->lead(['decisor_nome' => 'Carla Souza', 'enrichment_status' => 'done', 'contact_confidence' => 100, 'dono_confirmado_em' => now(), 'estrategia' => 'direto']);
        $lead->contacts()->create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => '+5547996918841', 'valor_e164' => '+5547996918841', 'line_type' => 'mobile',
            'origem' => 'indicacao', 'origens' => ['indicacao'], 'confianca' => 100, 'is_primary' => true, 'tem_whatsapp' => true, 'dono_confirmado_em' => now(),
        ]);

        Livewire::test(LeadDossier::class, ['empresa' => $this->empresa])
            ->dispatch('open-lead-dossier', id: $lead->id)
            ->assertSee(__('messages.owner_confirmed'))
            ->assertSee(__('messages.owner_confirmed_hint'));
    }

    public function test_the_company_block_and_the_list_line(): void
    {
        $lead = $this->lead([
            'cnpj' => '52562784000145', 'cnpj_match_status' => 'encontrado', 'cnpj_match_metodo' => 'nome', 'razao_social' => 'BOUTIQUE SALON LTDA',
            'porte' => 'ME', 'is_mei' => false, 'decisor_nome' => 'Carla Souza', 'decisor_cargo' => 'Sócio-Administrador', 'estrategia' => 'pedir_indicacao',
            'enrichment_status' => 'done', 'contact_confidence' => 40,
        ]);
        $lead->socios()->create(['empresa_id' => $this->empresa->id, 'nome' => 'CARLA SOUZA', 'qualificacao' => 'Sócio-Administrador', 'tipo' => 'pf', 'origem' => 'cnpj_receita']);
        $lead->contacts()->create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => '+5547999998888', 'valor_e164' => '+5547999998888', 'line_type' => 'mobile',
            'origem' => 'google_places', 'origens' => ['google_places'], 'confianca' => 40, 'is_primary' => true, 'tem_whatsapp' => true, 'business_name' => 'Boutique Salon',
        ]);

        Livewire::test(LeadDossier::class, ['empresa' => $this->empresa])
            ->dispatch('open-lead-dossier', id: $lead->id)
            ->assertSee('BOUTIQUE SALON LTDA')
            ->assertSee('52.562.784/0001-45')
            ->assertSee(__('messages.cnpj_found_by_nome'))
            ->assertSee('CARLA SOUZA')
            ->assertSee(__('messages.strategy_pedir_indicacao'))
            ->assertSee(__('messages.whatsapp_checked'))
            ->assertSee(__('messages.whatsapp_business_profile', ['nome' => 'Boutique Salon']));

        $this->actingAs($this->empresa->user);
        Livewire::test(LeadsTable::class, ['empresa' => $this->empresa])
            ->assertSee('Carla Souza')
            ->assertSee('52.562.784/0001-45');
    }

    private function lead(array $attributes): Lead
    {
        return Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Marcos Pereira', 'telefone' => '', 'source' => 'internet',
            'endereco' => 'R. Azambuja, 50 - Centro, Brusque - SC, 88350-000, Brasil', ...$attributes,
        ]);
    }
}
