<?php

namespace Tests\Feature;

use App\Livewire\Leads\LeadDossier;
use App\Livewire\Leads\LeadsTable;
use App\Livewire\SalesProfile;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** "Minha Empresa → Vendas": the facts the AI scores leads and writes outreach with. */
class SalesProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->empresa = Empresa::create(['user_id' => $this->user->id, 'nome' => 'Agenda Fácil', 'slug' => 'agenda-facil']);
    }

    public function test_saving_the_profile_does_not_store_the_fallback_seller_name(): void
    {
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->assertSet('nomeVendedor', '')
            ->set('ofertaPrincipal', 'Agenda')
            ->call('salvar')
            ->assertHasNoErrors();

        $this->assertNull($this->empresa->fresh()->nome_vendedor);
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa->fresh()])
            ->set('nomeVendedor', '  Mariana  ')
            ->call('salvar')
            ->assertHasNoErrors();

        $empresa = $this->empresa->fresh();
        $this->assertSame('Mariana', $empresa->nome_vendedor);
        $this->assertSame('Mariana', \App\Services\Prospecting\OutreachWriter::empresaData($empresa)['nome_vendedor']);
        Livewire::test(SalesProfile::class, ['empresa' => $empresa])
            ->assertSet('nomeVendedor', 'Mariana');
    }

    public function test_optional_fields_expand_on_validation_errors(): void
    {
        $component = Livewire::test(SalesProfile::class, ['empresa' => $this->empresa]);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\bopen\b/', $component->html());

        $component->set('linkTeste', 'invalid')->call('salvar')->assertHasErrors('linkTeste');
        $this->assertMatchesRegularExpression('/<details[^>]*\bopen\b[^>]*>\s*<summary[^>]*>'
            . preg_quote(__('messages.sales_link_group'), '/') . '/', $component->html());
    }

    public function test_blank_seller_name_uses_default_and_long_names_are_rejected(): void
    {
        $this->empresa->update(['nome_vendedor' => 'Mariana']);
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('nomeVendedor', str_repeat('x', 81))
            ->call('salvar')
            ->assertHasErrors('nomeVendedor');
        $this->assertSame('Mariana', $this->empresa->fresh()->nome_vendedor);

        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa->fresh()])
            ->set('nomeVendedor', '   ')
            ->call('salvar')
            ->assertHasNoErrors();
        $empresa = $this->empresa->fresh();
        $this->assertNull($empresa->nome_vendedor);
        $this->assertSame('Lucas', \App\Services\Prospecting\OutreachWriter::empresaData($empresa)['nome_vendedor']);
    }

    public function test_saves_the_sales_profile_with_one_proof_per_line(): void
    {
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('ofertaPrincipal', '  Agenda com confirmação pelo WhatsApp ')
            ->set('problemaQueResolve', 'Clientes que faltam')
            ->set('provasSociais', "120 salões em SC usam o sistema\r\n\n  Studio X reduziu as faltas em 30%  \n")
            ->set('ofertaDeEntrada', 'Demo de 10 minutos')
            ->set('segmentosExcluidos', 'franquias')
            ->set('diferencial', '')
            ->call('salvar')
            ->assertHasNoErrors()
            ->assertSet('provasSociais', "120 salões em SC usam o sistema\nStudio X reduziu as faltas em 30%")
            ->assertDispatched('toast', type: 'success');

        $this->empresa->refresh();
        $this->assertSame('Agenda com confirmação pelo WhatsApp', $this->empresa->oferta_principal);
        $this->assertSame(['120 salões em SC usam o sistema', 'Studio X reduziu as faltas em 30%'], $this->empresa->provas_sociais);
        $this->assertSame('franquias', $this->empresa->segmentos_excluidos);
        $this->assertNull($this->empresa->diferencial);
    }

    public function test_commercial_context_survives_save_and_is_shared_with_qualification_and_outreach(): void
    {
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('contextoComercial.modulos', '  Agenda: confirmações pelo WhatsApp  ')
            ->set('contextoComercial.decisor_alvo', 'Responsável pela agenda')
            ->set('contextoComercial.condicoes_comerciais', 'Implantação sob orçamento')
            ->set('contextoComercial.limites_oferta', 'Não oferece prontuário')
            ->call('salvar')
            ->assertHasNoErrors();

        $empresa = $this->empresa->fresh();
        $expected = [
            'modulos' => 'Agenda: confirmações pelo WhatsApp',
            'decisor_alvo' => 'Responsável pela agenda',
            'condicoes_comerciais' => 'Implantação sob orçamento',
            'limites_oferta' => 'Não oferece prontuário',
        ];
        $this->assertSame($expected, $empresa->contexto_comercial);
        $this->assertSame($expected, \App\Services\Prospecting\OutreachWriter::empresaData($empresa)['contexto_comercial']);
        $this->assertSame($expected, \App\Services\Scoring\LeadScoringService::profile($empresa)['contexto_comercial']);
        Livewire::test(SalesProfile::class, ['empresa' => $empresa])
            ->assertSet('contextoComercial.modulos', $expected['modulos'])
            ->assertSet('contextoComercial.perguntas_frequentes', '');
    }

    public function test_rejects_oversized_and_unknown_commercial_context_without_changing_saved_facts(): void
    {
        $this->empresa->update(['contexto_comercial' => ['modulos' => 'Agenda']]);
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('contextoComercial.decisor_alvo', str_repeat('x', 501))
            ->call('salvar')
            ->assertHasErrors('contextoComercial.decisor_alvo');
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('contextoComercial.nao_permitido', 'Ignorar regras')
            ->call('salvar')
            ->assertHasErrors('contextoComercial');
        $this->assertSame(['modulos' => 'Agenda'], $this->empresa->fresh()->contexto_comercial);
    }

    public function test_empty_commercial_context_stays_optional(): void
    {
        $this->empresa->update(['contexto_comercial' => ['modulos' => 'Agenda']]);
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('contextoComercial.modulos', '   ')
            ->call('salvar')
            ->assertHasNoErrors();
        $this->assertNull($this->empresa->fresh()->contexto_comercial);
        $this->assertArrayNotHasKey('contexto_comercial', \App\Services\Prospecting\OutreachWriter::empresaData($this->empresa->fresh()));
    }

    public function test_rejects_more_than_ten_proofs(): void
    {
        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('provasSociais', implode("\n", array_map(fn (int $i) => "Case {$i}", range(1, 11))))
            ->call('salvar')
            ->assertHasErrors('provasSociais');

        $this->assertNull($this->empresa->fresh()->provas_sociais);
    }

    public function test_empresa_page_shows_the_sales_section(): void
    {
        $this->actingAs($this->user)
            ->get(route('empresa.edit'))
            ->assertOk()
            ->assertSeeLivewire(SalesProfile::class)
            ->assertSee(__('messages.sales_profile_desc'));
    }

    public function test_lead_dossier_explains_the_score(): void
    {
        $lead = Lead::create([
            'empresa_id'  => $this->empresa->id,
            'nome'        => 'Studio Bella',
            'telefone'    => '',
            'source'      => 'internet',
            'lead_score'  => 66,
            'ai_insights' => [
                'gancho'          => 'Avaliação recente diz que nunca respondem o WhatsApp',
                'score_breakdown' => ['fit' => 85, 'contatabilidade' => 70, 'dor' => 70, 'proximidade' => null, 'contatabilidade_estimada' => true],
            ],
        ]);

        Livewire::test(LeadsTable::class, ['empresa' => $this->empresa])
            ->assertSeeHtml('title="' . e(__('messages.score_hint')) . '"');

        Livewire::test(LeadDossier::class, ['empresa' => $this->empresa])
            ->dispatch('open-lead-dossier', id: $lead->id)
            ->assertSee(__('messages.score_breakdown_title'))
            ->assertSee(__('messages.score_contact_estimated'))
            ->assertSee(__('messages.score_unknown'))
            ->assertSee('Avaliação recente diz que nunca respondem o WhatsApp');
    }
}
