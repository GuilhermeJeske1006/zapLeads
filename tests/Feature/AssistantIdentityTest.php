<?php

namespace Tests\Feature;

use App\Livewire\SalesProfile;
use App\Livewire\WhatsAppChannels;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Prospecting\OutreachMessageValidator;
use App\Services\Prospecting\ReplyPlaybook;
use App\Services\WhatsApp\SenderIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Each commercial number speaks as its assistant (Lia, Caio), quotes only valid prices and links only what the empresa allows. */
class AssistantIdentityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Empresa $empresa;
    private WhatsAppChannel $channel;
    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->empresa = Empresa::create(['user_id' => $this->user->id, 'nome' => 'Veddi', 'slug' => 'veddi-ai', 'bot_ativo' => true]);
        $this->channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => '9', 'provider_token' => 'token-9',
            'webhook_hmac_key' => str_repeat('k', 32), 'nome' => 'Comercial 1', 'numero' => '+5544900000001',
            'is_default' => true, 'ativo' => true, 'funcao' => WhatsAppChannel::FUNCAO_COMERCIAL,
        ]);
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria Bella', 'telefone' => '+5544988887777', 'source' => 'internet', 'status' => 'respondeu']);
        OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'etapa' => 0, 'status' => 'sent', 'texto_final' => 'Oi, como vocês recebem pedidos?']);
        $this->conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'telefone' => '+5544988887777',
            'whatsapp_channel_id' => $this->channel->id, 'status' => 'open', 'last_inbound_at' => now(),
        ]);
    }

    public function test_only_allowed_hosts_may_be_linked(): void
    {
        $hosts = OutreachMessageValidator::hosts(['https://app.veddi.com.br/cadastro', 'www.veddi.com.br', 'lixo', '']);
        $this->assertSame(['app.veddi.com.br', 'veddi.com.br'], $hosts);

        $ok = 'Pode criar sua conta em https://app.veddi.com.br/cadastro quando quiser, combinado?';
        $this->assertNotContains('link', OutreachMessageValidator::violations($ok, '', false, $hosts));
        $this->assertNotContains('link', OutreachMessageValidator::violations('Veja em ajuda.veddi.com.br/pdv, ok?', '', false, $hosts));
        $this->assertContains('link', OutreachMessageValidator::violations($ok, '', false, []));
        $this->assertContains('link', OutreachMessageValidator::violations('Veja em https://veddi.com.br.golpe.io/x, ok?', '', false, $hosts));
        $this->assertContains('too_long', OutreachMessageValidator::violations(str_repeat('a ', 140) . ' https://app.veddi.com.br/cadastro?', '', false, $hosts));
    }

    public function test_the_sales_profile_saves_allowed_links_one_per_line(): void
    {
        $this->actingAs($this->user);

        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa])
            ->set('linksPermitidos', "app.veddi.com.br/cadastro\n\n https://veddi.com.br/ajuda ")
            ->call('salvar')
            ->assertHasNoErrors();

        $this->assertSame(['https://app.veddi.com.br/cadastro', 'https://veddi.com.br/ajuda'], $this->empresa->fresh()->links_permitidos);

        Livewire::test(SalesProfile::class, ['empresa' => $this->empresa->fresh()])
            ->assertSet('linksPermitidos', "https://app.veddi.com.br/cadastro\nhttps://veddi.com.br/ajuda")
            ->set('linksPermitidos', 'não é um link')
            ->call('salvar')
            ->assertHasErrors('linksPermitidos');
    }

    public function test_the_channel_screen_names_the_assistant(): void
    {
        $this->actingAs($this->user);

        Livewire::test(WhatsAppChannels::class, ['empresaId' => $this->empresa->id])
            ->call('editar', $this->channel->id)
            ->set('assistenteNome', '  Lia ')
            ->call('salvar')
            ->assertHasNoErrors();

        $this->assertSame('Lia', $this->channel->fresh()->assistente_nome);
        $this->assertSame('Lia', app(SenderIdentity::class)->name($this->empresa, $this->channel->fresh()));
    }

    public function test_the_support_bot_speaks_as_the_numbers_assistant_over_its_own_instructions(): void
    {
        $system = fn () => (new \ReflectionMethod(\App\Services\Agents\AgentEngine::class, 'system'))->invoke(
            app(\App\Services\Agents\AgentEngine::class), $this->conversation->fresh(),
            ['objetivo' => '', 'instrucoes' => 'Você é Alex, atendente da loja.', 'tom' => '', 'handoff' => true, 'catalogo' => false],
        );

        $this->assertStringNotContainsString('IDENTIDADE_DO_ASSISTENTE', $system());
        $this->assertNull(SenderIdentity::assistantRule($this->empresa, $this->channel));

        $this->channel->update(['funcao' => WhatsAppChannel::FUNCAO_OFICIAL, 'assistente_nome' => 'Lia']);

        $prompt = $system();
        $this->assertStringContainsString('neste número você é Lia', $prompt);
        $this->assertGreaterThan(strpos($prompt, 'Você é Alex'), strpos($prompt, 'neste número você é Lia'));
        // Another empresa's channel never lends its name.
        $other = (new Empresa(['nome' => 'Outra']))->forceFill(['id' => $this->empresa->id + 1]);
        $this->assertNull(SenderIdentity::assistantRule($other, $this->channel->fresh()));
    }

    public function test_the_playbook_speaks_as_the_assistant_with_valid_prices_and_allowed_links(): void
    {
        $playbook = ReplyPlaybook::for($this->conversation);
        $this->assertStringNotContainsString('IDENTIDADE_DO_ASSISTENTE: você é', $playbook['system']);
        $this->assertStringContainsString('IDENTIDADE COMERCIAL', $playbook['system']);
        $this->assertStringContainsString('não há tabela de preços vigente', $playbook['system']);
        $this->assertStringNotContainsString('LINKS_PERMITIDOS: só', $playbook['system']);
        $this->assertSame([], $playbook['links']);

        $this->channel->update(['assistente_nome' => 'Lia']);
        $this->empresa->update(['links_permitidos' => ['https://app.veddi.com.br/cadastro']]);
        $knowledge = app(KnowledgeService::class);
        $knowledge->ingest($knowledge->createBase($this->empresa, 'Comercial'), 'Planos', 'Plano mensal R$ 99 por filial; filial extra R$ 79.', null, [
            'tipo' => Document::TIPO_PRECO, 'valido_ate' => now()->addMonth(),
        ]);

        $playbook = ReplyPlaybook::for($this->conversation->fresh());
        $this->assertStringContainsString('IDENTIDADE_DO_ASSISTENTE: você é Lia', $playbook['system']);
        $this->assertStringNotContainsString('IDENTIDADE COMERCIAL', $playbook['system']);
        $this->assertStringContainsString('PRECOS_VALIDOS', $playbook['system']);
        $this->assertStringContainsString('R$ 99 por filial', $playbook['system']);
        $this->assertStringContainsString('R$ 79', $playbook['sources']);
        $this->assertStringContainsString('https://app.veddi.com.br/cadastro', $playbook['system']);
        $this->assertSame(['app.veddi.com.br'], $playbook['links']);

        $this->travel(32)->days();
        $this->assertStringContainsString('não há tabela de preços vigente', ReplyPlaybook::for($this->conversation->fresh())['system']);
    }
}
