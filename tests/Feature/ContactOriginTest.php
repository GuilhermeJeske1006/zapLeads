<?php

namespace Tests\Feature;

use App\Models\ContactPermission;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Services\AIService;
use App\Services\Prospecting\ConversationActions;
use App\Services\Prospecting\ContactOrigin;
use App\Services\Prospecting\OutreachWriter;
use App\Services\Prospecting\ProspectingPlaybook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class ContactOriginTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['prospecting.require_permission' => true]);
        $this->empresa = $this->empresa();
        $this->empresa->forceFill(['legitimo_interesse_em' => now(), 'legitimo_interesse_versao' => 'test'])->save();
        $this->channel($this->empresa);
    }

    public function test_the_origin_told_is_the_recorded_one(): void
    {
        $phrases = [
            'website_wa_link' => 'no site de vocês', 'google_places' => 'no Google', 'overture' => 'na internet',
            'cnpj_receita' => 'no cadastro do CNPJ de vocês', 'indicacao' => null, 'manual' => null,
        ];
        foreach ($phrases as $origem => $phrase) {
            $this->assertSame($phrase, ContactOrigin::forOpening($this->coldLead($origem)), $origem);
        }
    }

    public function test_a_number_with_a_recorded_permission_is_told_no_origin(): void
    {
        $lead = $this->coldLead('website_tel');
        $this->permit($lead);

        $this->assertNull(ContactOrigin::forOpening($lead));
    }

    public function test_the_first_message_goes_out_as_written_with_the_origin_in_its_data(): void
    {
        $lead = $this->coldLead('website_tel');
        $text = 'Oi! Achei esse número no site de vocês: como anotam os pedidos hoje?';
        $this->mock(AIService::class)->shouldReceive('gerarAbordagem')->once()
            ->withArgs(fn ($empresa, $data) => $data['origem_do_numero'] === 'no site de vocês')
            ->andReturn(['dor_hipotese' => '', 'variantes' => array_map(
                fn (string $angle) => ['angulo' => $angle, 'mensagem' => $text, 'gancho_usado' => null], AIService::ANGULOS)]);

        $written = app(OutreachWriter::class)->firstMessage($lead);

        $this->assertSame($text, $written['variantes'][0]['mensagem']);
    }

    public function test_the_playbook_asks_for_the_origin_and_refuses_the_mailing_list_tone(): void
    {
        $this->empresa->forceFill(['playbook_prospeccao' => ['chave' => ProspectingPlaybook::VEDDI, 'canal_id' => $this->empresa->whatsappChannels()->value('id')]])->save();
        $playbook = ProspectingPlaybook::for($this->empresa->fresh(), $this->empresa->whatsappChannels()->first());
        $intro = "Oi, sou a {$playbook->introduction()}! ";
        $ok = $intro . 'Achei esse número no site de vocês e gostaria de saber: como vocês anotam os pedidos hoje?';

        $this->assertSame([], $playbook->openingViolations($ok, 'no site de vocês'));
        $this->assertContains('origem:no Google', $playbook->openingViolations($ok, 'no Google'));
        $this->assertContains('origem_sem_fonte', $playbook->openingViolations($ok));
        $this->assertContains('rede_social', $playbook->openingViolations($intro . 'Achei vocês pelo Instagram. Como anotam os pedidos?'));
        $this->assertContains('pede_sair', $playbook->openingViolations($ok . ' Se não quiser receber mensagens, responda "sair".', 'no site de vocês'));
    }

    public function test_buying_signals_are_recognised(): void
    {
        foreach (['quero contratar', 'Quero ver uma demonstração', 'pode chamar o vendedor?'] as $text) {
            $this->assertTrue(ConversationActions::isBuyingSignal($text), $text);
        }
        foreach (['não quero demonstração', 'quanto custa?', 'bom dia'] as $text) {
            $this->assertFalse(ConversationActions::isBuyingSignal($text), $text);
        }
    }

    public function test_the_privacy_page_is_public_and_names_who_answers(): void
    {
        $this->empresa->update([
            'slug' => 'veddi-teste', 'razao_social' => 'Exemplo Tech Ltda', 'cnpj' => '12.345.678/0001-90',
            'email_privacidade' => 'dados@exemplo.com.br', 'url_privacidade' => 'https://exemplo.com.br/politica',
        ]);

        $this->get('/privacidade/veddi-teste')->assertOk()
            ->assertSee('Exemplo Tech Ltda')->assertSee('https://exemplo.com.br/politica')->assertSee('12.345.678/0001-90')->assertSee('dados@exemplo.com.br')
            ->assertSee('90 dias')->assertSee('responda "sair"');
        $this->get('/autorizar/veddi-teste')->assertOk()->assertSee('/privacidade/veddi-teste');
    }

    /** A lead whose number came from $origem, with no permission recorded. */
    private function coldLead(string $origem): Lead
    {
        $lead = $this->lead($this->empresa);
        ContactPermission::where('telefone_e164', $lead->telefone_e164)->delete();
        LeadContact::create([
            'lead_id' => $lead->id, 'empresa_id' => $this->empresa->id, 'tipo' => 'telefone',
            'valor' => $lead->telefone, 'valor_e164' => $lead->telefone_e164, 'origem' => $origem,
            'origens' => [$origem], 'confianca' => 80, 'is_primary' => true, 'tem_whatsapp' => true,
        ]);

        return $lead;
    }
}
