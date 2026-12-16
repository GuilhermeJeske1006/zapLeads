<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Jobs\DeliverAutomatedReplyJob;
use App\Livewire\Autopilot\AutopilotPanel;
use App\Livewire\Chat\ChatPanel;
use App\Models\AutomationIncident;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Notifications\ContactWentSilent;
use App\Notifications\OperationAlert;
use App\Notifications\ProspectNeedsYou;
use App\Services\AIService;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
use App\Services\Prospecting\OutreachService;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class HumanHandoverNotificationAndFullAiFlowTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setLocale('pt_BR');
    }

    public function test_chat_panel_opens_deep_linked_conversation_filters_awaiting_human_and_blocks_cross_tenant(): void
    {
        $empresa = $this->empresa();
        $other = $this->empresa();
        $this->actingAs($empresa->user);

        $botConv = Conversation::create([
            'empresa_id' => $empresa->id, 'telefone' => '+5547991111111',
            'nome_contato' => 'Cliente Bot', 'status' => 'active', 'automation_mode' => 'bot',
            'last_message_at' => now()->subMinute(),
        ]);
        $humanConv = Conversation::create([
            'empresa_id' => $empresa->id, 'telefone' => '+5547992222222',
            'nome_contato' => 'Cliente Humano', 'status' => 'active', 'automation_mode' => 'awaiting_human',
            'human_requested_at' => now(), 'last_message_at' => now(),
        ]);
        $foreignConv = Conversation::create([
            'empresa_id' => $other->id, 'telefone' => '+5547993333333',
            'nome_contato' => 'Outro Tenant', 'status' => 'active', 'automation_mode' => 'awaiting_human',
        ]);

        // Deep-link selects own conversation automatically.
        Livewire::withQueryParams(['conversation' => $humanConv->id])
            ->test(ChatPanel::class)
            ->assertSet('activeConversationId', $humanConv->id)
            ->assertSee('Aguardando humano');

        // Foreign tenant conversation ID is ignored cleanly.
        Livewire::withQueryParams(['conversation' => $foreignConv->id])
            ->test(ChatPanel::class)
            ->assertSet('activeConversationId', null);

        // Filter pill isolates awaiting_human conversations.
        Livewire::withQueryParams(['filter' => 'awaiting_human'])
            ->test(ChatPanel::class)
            ->assertSet('modeFilter', 'awaiting_human')
            ->assertSee('Cliente Humano')
            ->assertDontSee('Cliente Bot');

        // Nav badge shows awaiting_human count on /chat page.
        $this->get(route('chat.index', ['conversation' => $humanConv->id]))
            ->assertOk()
            ->assertSee('Cliente Humano');
    }

    public function test_ask_for_human_notifies_owner_by_email_and_whatsapp_with_direct_conversation_link(): void
    {
        Notification::fake();

        $empresa = $this->empresa([
            'notificar_dono_whatsapp' => true,
            'notificar_dono_telefone' => '+5547999990000',
        ]);
        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider_account_id' => '1', 'provider_token' => 'tok',
            'webhook_hmac_key' => str_repeat('a', 32), 'nome' => 'Vendas', 'numero' => '+5547900000001',
            'status' => 'connected', 'is_default' => true, 'ativo' => true,
        ]);
        $lead = Lead::create([
            'empresa_id' => $empresa->id, 'nome' => 'Clínica Vida', 'telefone' => '+5547992801006',
            'source' => 'internet', 'status' => 'respondeu',
        ]);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'whatsapp_channel_id' => $channel->id, 'lead_id' => $lead->id,
            'telefone' => '+5547992801006', 'status' => 'active', 'automation_mode' => 'bot',
        ]);
        $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Quero falar sobre contrato anual.', 'type' => 'text', 'status' => 'delivered',
        ]);

        $sentWhatsApp = [];
        $whatsApp = Mockery::mock(WhatsAppService::class);
        $whatsApp->shouldReceive('sendTextMessage')->once()->andReturnUsing(function ($phone, $text) use (&$sentWhatsApp) {
            $sentWhatsApp[] = ['phone' => $phone, 'text' => $text];

            return ['success' => true];
        });
        $this->app->instance(WhatsAppService::class, $whatsApp);

        app(OutreachService::class)->askForHuman($conversation, $lead);

        $expectedUrl = route('chat.index', ['conversation' => $conversation->id]);

        Notification::assertSentTo($empresa->user, ProspectNeedsYou::class, function (ProspectNeedsYou $notification) use ($empresa, $conversation, $expectedUrl) {
            $mail = $notification->toMail($empresa->user);

            return $notification->conversationId === $conversation->id
                && $mail->actionUrl === $expectedUrl;
        });

        $this->assertCount(1, $sentWhatsApp);
        $this->assertSame('+5547999990000', $sentWhatsApp[0]['phone']);
        $this->assertStringContainsString('Clínica Vida', $sentWhatsApp[0]['text']);
        $this->assertStringContainsString('Quero falar sobre contrato anual.', $sentWhatsApp[0]['text']);
        $this->assertStringContainsString($expectedUrl, $sentWhatsApp[0]['text']);

        // ContactWentSilent and OperationAlert for human incidents also deep-link to the exact conversation.
        $silentMail = (new ContactWentSilent($conversation->id, 60))->toMail($empresa->user);
        $this->assertSame($expectedUrl, $silentMail->actionUrl);

        $incident = AutomationIncident::create([
            'empresa_id' => $empresa->id,
            'key' => "human:{$conversation->id}",
            'severity' => 'critical',
            'details' => ['conversation_id' => $conversation->id],
        ]);
        $alertMail = (new OperationAlert($incident))->toMail($empresa->user);
        $this->assertSame($expectedUrl, $alertMail->actionUrl);

        // AutopilotPanel renders the direct conversation link for open human incidents.
        $this->actingAs($empresa->user);
        Livewire::test(AutopilotPanel::class, ['empresa' => $empresa])
            ->assertSee($expectedUrl, false);
    }

    public function test_full_ai_flow_toggle_prevents_soft_human_pause_but_honors_explicit_human_request(): void
    {
        Queue::fake([DeliverAutomatedReplyJob::class]);
        Notification::fake();

        $empresa = $this->empresa(['bot_ativo' => true, 'bot_fluxo_completo_ia' => false]);
        $this->actingAs($empresa->user);

        Livewire::test(AutopilotPanel::class, ['empresa' => $empresa])
            ->set('botFluxoCompletoIa', true)
            ->call('salvarSupervisao')
            ->assertHasNoErrors();

        $empresa->refresh();
        $this->assertTrue($empresa->bot_fluxo_completo_ia);

        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider_account_id' => '2', 'provider_token' => 'tok2',
            'webhook_hmac_key' => str_repeat('b', 32), 'nome' => 'Vendas', 'numero' => '+5547900000002',
            'status' => 'connected', 'is_default' => true, 'ativo' => true,
        ]);
        $lead = Lead::create([
            'empresa_id' => $empresa->id, 'nome' => 'Oficina Central', 'telefone' => '+5547992801007',
            'source' => 'manual', 'status' => 'abordado', 'estrategia' => 'direto',
        ]);
        OutreachDraft::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'whatsapp_channel_id' => $channel->id,
            'etapa' => 0, 'status' => 'sent', 'texto_final' => 'Oi! Tudo bem?', 'enviado_at' => now()->subMinute(),
        ]);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'whatsapp_channel_id' => $channel->id, 'lead_id' => $lead->id,
            'telefone' => '+5547992801007', 'status' => 'active', 'automation_mode' => 'bot',
        ]);

        // Soft etapa = 'humano' when lead did NOT ask for a human: stays in bot mode.
        $msg1 = $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Vocês integram com ERP próprio?', 'type' => 'text', 'status' => 'delivered',
        ]);
        $ai1 = Mockery::mock(AIService::class);
        $ai1->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'mensagem' => 'Podemos alinhar os detalhes técnicos da integração numa conversa rápida de 10 minutos. Prefere amanhã de manhã ou à tarde?',
            'etapa' => 'humano',
            'papel_declarado' => 'nenhum',
            'reuniao_quando' => null,
            'reuniao_inicio' => null,
            'reuniao_cancelada' => false,
            'material_id' => null,
            'retorno' => ['acao' => 'nenhuma'],
        ]);
        $this->app->instance(AIService::class, $ai1);

        (new AutoRespondJob($conversation, 'Vocês integram com ERP próprio?', $msg1->id))->handle(
            $ai1,
            app(WhatsAppService::class),
            app(OutreachService::class),
            app(MeetingService::class),
            app(AvailabilityService::class),
            app(TenantContext::class),
        );

        $this->assertSame('bot', $conversation->fresh()->automation_mode);

        // Explicit human request still escalates to awaiting_human.
        $msg2 = $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Quero falar com uma pessoa de verdade', 'type' => 'text', 'status' => 'delivered',
        ]);
        $ai2 = Mockery::mock(AIService::class);
        $ai2->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'mensagem' => 'Claro! Alguém da equipe já vai continuar por aqui.',
            'etapa' => 'humano',
            'papel_declarado' => 'nenhum',
            'reuniao_quando' => null,
            'reuniao_inicio' => null,
            'reuniao_cancelada' => false,
            'material_id' => null,
            'retorno' => ['acao' => 'nenhuma'],
        ]);
        $this->app->instance(AIService::class, $ai2);

        (new AutoRespondJob($conversation, 'Quero falar com uma pessoa de verdade', $msg2->id))->handle(
            $ai2,
            app(WhatsAppService::class),
            app(OutreachService::class),
            app(MeetingService::class),
            app(AvailabilityService::class),
            app(TenantContext::class),
        );

        $this->assertSame('awaiting_human', $conversation->fresh()->automation_mode);
    }
}
