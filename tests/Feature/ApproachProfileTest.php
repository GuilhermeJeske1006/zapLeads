<?php

namespace Tests\Feature;

use App\Livewire\SalesProfile;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Services\Prospecting\ApproachProfile;
use App\Services\Prospecting\OutreachWriter;
use App\Services\Prospecting\ReplyPlaybook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** The approach changes with the lead's company (porte), its customers and its ramo. */
class ApproachProfileTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
    }

    public function test_a_mei_barbershop_is_a_solo_owner_who_sells_to_consumers(): void
    {
        $profile = ApproachProfile::for($this->lead(['nome' => 'Barbearia do Zé', 'porte' => 'MEI', 'is_mei' => true]));

        $this->assertSame(['beleza e estética', 'autonomo', 'consumidor_final'], [$profile['ramo'], $profile['tipo_de_empresa'], $profile['tipo_de_cliente']]);
        $this->assertStringContainsString('sozinho', $profile['como_abordar'][0]);
        $this->assertStringContainsString('consumidor final', $profile['como_abordar'][1]);
        $this->assertArrayHasKey('temas_provaveis', $profile);
    }

    public function test_a_large_company_selling_to_other_companies_gets_a_formal_approach(): void
    {
        $profile = ApproachProfile::for($this->lead(['nome' => 'Silva Transportadora e Logística', 'porte' => 'DEMAIS']));

        $this->assertSame(['indústria, atacado e logística', 'media_grande', 'empresas'], [$profile['ramo'], $profile['tipo_de_empresa'], $profile['tipo_de_cliente']]);
        $this->assertStringContainsString('formal', $profile['como_abordar'][0]);
        $this->assertStringContainsString('outra empresa', $profile['como_abordar'][1]);
    }

    public function test_the_ramo_comes_from_the_places_category_and_the_cnae_too(): void
    {
        $this->assertSame('beleza e estética', ApproachProfile::for($this->lead(['nome' => 'Studio Zé', 'ai_insights' => ['types' => ['barber_shop']]]))['ramo']);
        $this->assertSame('serviços para empresas', ApproachProfile::for($this->lead(['nome' => 'Souza & Filhos', 'dossie' => ['cnae' => 'Atividades de contabilidade']]))['ramo']);
    }

    public function test_the_most_specific_word_wins_and_short_words_match_whole_only(): void
    {
        // "estetica automotiva" is longer than "estetica": it is a car shop, not a beauty salon.
        $this->assertSame('automotivo', ApproachProfile::for($this->lead(['nome' => 'Estetica Automotiva Brilho']))['ramo']);
        // "bar" is not "barbearia"; and "Barros Materiais" is not a bar.
        $this->assertArrayNotHasKey('ramo', ApproachProfile::for($this->lead(['nome' => 'Casa Barros'])));
    }

    public function test_what_the_data_does_not_show_is_left_out(): void
    {
        $this->assertSame([], ApproachProfile::for($this->lead(['nome' => 'Casa Barros'])));
        $this->assertArrayNotHasKey('perfil_de_abordagem', OutreachWriter::leadData($this->lead(['nome' => 'Casa Barros'])));
    }

    public function test_the_sellers_focus_for_a_segment_reaches_the_lead_data(): void
    {
        $this->empresa->update(['abordagens_segmento' => [
            ['segmentos' => 'restaurante, pizzaria', 'foco' => 'Cardápio e pedidos pelo WhatsApp'],
            ['segmentos' => 'barbearia, salão', 'foco' => 'Agenda online e lembrete para reduzir faltas'],
        ]]);

        $barber = OutreachWriter::leadData($this->lead(['nome' => 'Barbearia do Zé']));
        $other = OutreachWriter::leadData($this->lead(['nome' => 'Padaria Doce']));

        $this->assertSame('Agenda online e lembrete para reduzir faltas', $barber['perfil_de_abordagem']['foco_do_segmento']);
        $this->assertArrayNotHasKey('foco_do_segmento', $other['perfil_de_abordagem']);
    }

    public function test_the_sellers_examples_for_a_segment_reach_the_lead_data_and_alone_make_a_row(): void
    {
        $this->empresa->update(['abordagens_segmento' => ApproachProfile::normalize([
            ['segmentos' => 'barbearia', 'foco' => '', 'exemplos' => '  Lembrete automático no dia anterior reduz faltas  '],
            ['segmentos' => 'padaria', 'foco' => '', 'exemplos' => ''],
        ])]);

        $barber = OutreachWriter::leadData($this->lead(['nome' => 'Barbearia do Zé']));

        $this->assertSame('Lembrete automático no dia anterior reduz faltas', $barber['perfil_de_abordagem']['exemplos_do_ramo']);
        $this->assertArrayNotHasKey('foco_do_segmento', $barber['perfil_de_abordagem']);
        $this->assertCount(1, $this->empresa->fresh()->abordagens_segmento);
    }

    public function test_the_reply_follows_the_same_profile(): void
    {
        $lead = $this->lead(['nome' => 'Barbearia do Zé', 'telefone' => '+5547988887777', 'porte' => 'MEI', 'is_mei' => true]);
        OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'etapa' => 0, 'status' => 'sent', 'texto_final' => 'Oi!']);
        $conversation = Conversation::create(['empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'telefone' => '+5547988887777', 'status' => 'active']);

        $system = ReplyPlaybook::for($conversation)['system'];

        $this->assertStringContainsString('ADAPTAÇÃO AO PERFIL', $system);
        $this->assertStringContainsString('"tipo_de_empresa":"autonomo"', $system);
    }

    public function test_the_seller_edits_the_approaches_and_empty_rows_are_dropped(): void
    {
        $user = $this->empresa->user;
        $user->forceFill(['onboarding_completed_at' => now()])->save();

        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->call('addAbordagem')
            ->set('abordagensSegmento.0.segmentos', ' barbearia, salão ')
            ->set('abordagensSegmento.0.foco', 'Agenda online')
            ->call('addAbordagem')
            ->set('abordagensSegmento.1.segmentos', 'academia')
            ->call('salvar')
            ->assertHasNoErrors()
            ->assertSet('abordagensSegmento', [['segmentos' => 'barbearia, salão', 'foco' => 'Agenda online']]);

        $this->assertSame([['segmentos' => 'barbearia, salão', 'foco' => 'Agenda online']], $this->empresa->fresh()->abordagens_segmento);

        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa->fresh()])
            ->assertSet('abordagensSegmento', [['segmentos' => 'barbearia, salão', 'foco' => 'Agenda online']])
            ->call('removeAbordagem', 0)
            ->call('salvar');
        $this->assertNull($this->empresa->fresh()->abordagens_segmento);
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::create($attributes + ['empresa_id' => $this->empresa->id, 'telefone' => '+5547999990000', 'source' => 'internet', 'status' => 'novo'])->fresh();
    }
}
