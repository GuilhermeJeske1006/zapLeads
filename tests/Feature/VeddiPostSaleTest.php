<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\CustomerMilestone;
use App\Models\Empresa;
use App\Models\IntegrationEvent;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\VeddiCliente;
use App\Models\WhatsAppChannel;
use App\Services\Handoff\HandoffService;
use App\Services\PostSale\PostSaleContext;
use App\Services\Prospecting\OutboundMessagePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VeddiPostSaleTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private string $secret = 'whsec_test_secret';
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SendWhatsAppMessageJob::class]);

        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->token = str_repeat('t', 40);
        $this->empresa = Empresa::create(['user_id' => $user->id, 'nome' => 'Veddi', 'bot_ativo' => true]);
        $this->empresa->forceFill(['veddi_webhook_token' => $this->token, 'veddi_webhook_secret' => $this->secret])->save();
    }

    public function test_only_signed_fresh_events_are_accepted_and_each_id_once(): void
    {
        $body = $this->envelope('evt_1', 'trial.started', $this->contract());

        $this->send($body, signature: 'sha256=' . str_repeat('0', 64))->assertStatus(401);
        $this->send($body, timestamp: time() - 301)->assertStatus(401);
        $this->postJson('/webhook/veddi/' . str_repeat('x', 40), [])->assertStatus(404);
        $this->assertSame(0, IntegrationEvent::count());

        $this->send($body)->assertStatus(202);
        $this->send($body)->assertOk()->assertJson(['duplicate' => true]);
        $this->send($this->envelope('ping_1', 'ping', []))->assertOk();

        $this->assertSame(1, IntegrationEvent::count());
        $event = IntegrationEvent::first();
        $this->assertSame(IntegrationEvent::PROCESSED, $event->status);
        $this->assertSame('cmp_1', $event->external_company_id);
        // Customer data is encrypted at rest.
        $this->assertStringNotContainsString('47999990000', (string) \DB::table('integration_events')->value('payload'));
    }

    public function test_trial_creates_the_customer_links_the_lead_and_waits_for_post_sale_to_be_on(): void
    {
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cantina', 'telefone' => '+5547999990000', 'status' => 'reuniao', 'origem' => 'internet']);

        $task = \App\Models\OpportunityTask::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'kind' => 'check_registration',
            'source_key' => 'registration:1', 'due_at' => now()->addDay(), 'status' => 'open',
        ]);
        $this->send($this->envelope('evt_1', 'trial.started', $this->contract()))->assertStatus(202);

        $cliente = VeddiCliente::firstOrFail();
        $this->assertSame('done', $task->fresh()->status);
        $this->assertSame('closed', app(\App\Services\Prospecting\OpportunityFollowUp::class)->next($lead)['kind']);
        $watch = app(\App\Services\PostSale\ImplementationWatch::class);
        $trial = $cliente->milestones()->firstOrFail();
        $this->travelTo($trial->occurred_at->copy()->addHours(23));
        $this->assertCount(0, $watch->pending($this->empresa));
        $this->travel(5)->days();
        $this->assertSame(['menu', 'order', 'trial'], $watch->pending($this->empresa)->sole()['issues']);
        $this->travelBack();
        $this->assertSame(VeddiCliente::ETAPA_TRIAL, $cliente->etapa);
        $this->assertSame($lead->id, $cliente->lead_id);
        $this->assertSame('+5547999990000', $cliente->telefone_e164);
        $this->assertSame([['id' => 'f1', 'nome' => 'Centro']], $cliente->filiais);
        $this->assertSame('reuniao', $lead->fresh()->status);
        // Off by default: nothing is sent.
        $this->assertSame(0, Message::count());

        $this->empresa->update(['pos_venda_ativo' => true]);
        $official = $this->channel(WhatsAppChannel::FUNCAO_OFICIAL, 'Lia');
        $this->channel(WhatsAppChannel::FUNCAO_COMERCIAL, 'Caio');

        $this->send($this->envelope('evt_2', 'subscription.activated', $this->contract(), '2026-12-10T10:00:00Z'))->assertStatus(202);

        $this->assertSame('convertido', $lead->fresh()->status);
        $message = Message::sole();
        $this->assertSame('post_sale', $message->automation_purpose);
        $this->assertSame($official->id, $message->conversation->whatsapp_channel_id);
        $this->assertStringContainsString('Oi, Ana! Aqui é Lia, da Veddi.', $message->message);
        $this->assertStringContainsString('Cantina da Ana', $message->message);
        $this->assertNull(app(OutboundMessagePolicy::class)->reason($message, $this->empresa->id, '+5547999990000'));
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);

        // Repeats and later events never welcome twice.
        $this->send($this->envelope('evt_3', 'trial.started', $this->contract()))->assertStatus(202);
        $this->assertSame(1, Message::count());
        $this->send($this->envelope('evt_4', 'order.completed', ['id' => 'real-1']));
        $this->assertSame('Saiu o primeiro pedido! Parabéns, pessoal! 🎉', Message::latest('id')->value('message'));
    }

    public function test_out_of_order_events_never_move_the_customer_back(): void
    {
        $this->send($this->envelope('c1', 'subscription.cancelled', [], '2026-12-12T10:00:00Z'));
        $this->send($this->envelope('a1', 'subscription.activated', $this->contract(), '2026-12-05T10:00:00Z'));
        $this->assertSame(VeddiCliente::ETAPA_CANCELADO, VeddiCliente::sole()->etapa);

        // A later re-subscription does count.
        $this->send($this->envelope('a2', 'subscription.activated', $this->contract(), '2026-12-14T10:00:00Z'));
        $this->assertSame(VeddiCliente::ETAPA_ATIVO, VeddiCliente::sole()->etapa);
    }

    public function test_test_orders_do_not_count_and_a_cancelled_first_order_is_taken_back(): void
    {
        $this->send($this->envelope('t1', 'trial.started', $this->contract()));
        $this->send($this->envelope('o0', 'order.completed', ['id' => 'P-0', 'test' => true]));
        $this->assertSame('pedido_teste', IntegrationEvent::where('event_id', 'o0')->value('erro'));
        $this->assertFalse(VeddiCliente::sole()->hasMilestone(CustomerMilestone::FIRST_ORDER));

        $this->send($this->envelope('o1', 'order.status_changed', ['id' => 'P-1', 'status' => 'entregue']));
        $this->assertTrue(VeddiCliente::sole()->hasMilestone(CustomerMilestone::FIRST_ORDER));

        $this->send($this->envelope('o2', 'order.status_changed', ['id' => 'P-1', 'status' => 'cancelado']));
        $this->assertFalse(VeddiCliente::sole()->hasMilestone(CustomerMilestone::FIRST_ORDER));
    }

    public function test_an_open_case_or_a_commercial_number_stops_post_sale(): void
    {
        $this->empresa->update(['pos_venda_ativo' => true]);
        $official = $this->channel(WhatsAppChannel::FUNCAO_OFICIAL, 'Lia');
        $commercial = $this->channel(WhatsAppChannel::FUNCAO_COMERCIAL, 'Caio');
        $conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => '+5547999990000', 'status' => 'active',
            'whatsapp_channel_id' => $official->id,
        ]);
        app(HandoffService::class)->open($conversation, 'reclamacao', 'Pedido atrasou');
        $conversation->refresh()->forceFill(['automation_mode' => 'bot'])->save();

        $this->send($this->envelope('t1', 'trial.started', $this->contract()));
        $this->assertSame(0, Message::count());

        // At the provider boundary too: post-sale from a commercial number is refused.
        $other = Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => '+5547988887777', 'status' => 'active',
            'whatsapp_channel_id' => $commercial->id, 'channel_scope_id' => 9,
        ]);
        $message = Message::create(['conversation_id' => $other->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text', 'status' => 'sending', 'automation_purpose' => 'post_sale']);
        $this->assertSame('not_official_channel', app(OutboundMessagePolicy::class)->reason($message, $this->empresa->id, '+5547988887777'));
    }

    public function test_the_official_agent_gets_the_customer_facts_and_the_skill(): void
    {
        $official = $this->channel(WhatsAppChannel::FUNCAO_OFICIAL, 'Lia');
        $commercial = $this->channel(WhatsAppChannel::FUNCAO_COMERCIAL, 'Caio');
        $this->send($this->envelope('a1', 'subscription.activated', $this->contract() + ['modulos' => ['PDV', 'Garçom']]));

        $onOfficial = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547999990000', 'status' => 'active', 'whatsapp_channel_id' => $official->id]);
        $onCommercial = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547999990000', 'status' => 'active', 'whatsapp_channel_id' => $commercial->id, 'channel_scope_id' => 9]);

        $context = app(PostSaleContext::class)->for($onOfficial);
        $this->assertStringContainsString('"etapa":"ativo"', $context);
        $this->assertStringContainsString('"modulos":["PDV","Garçom"]', $context);
        $this->assertStringContainsString('# Pós-venda do Veddi', $context);
        $this->assertStringNotContainsString('Saída de trabalho assistido', $context);
        $this->assertNull(app(PostSaleContext::class)->for($onCommercial));
    }

    private function contract(): array
    {
        return [
            'contato' => ['nome' => 'Ana Souza', 'telefone' => '(47) 99999-0000'],
            'empresa' => ['nome' => 'Cantina da Ana'],
            'filiais' => [['id' => 'f1', 'nome' => 'Centro']],
        ];
    }

    private function envelope(string $id, string $event, array $data, ?string $at = null): string
    {
        return json_encode([
            'id' => $id, 'event' => $event, 'api_version' => 'v1', 'company_id' => 'cmp_1',
            'created_at' => $at ?? now()->toIso8601String(), 'data' => $data,
        ]);
    }

    private function send(string $body, ?string $signature = null, ?int $timestamp = null)
    {
        $timestamp ??= time();
        $signature ??= 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $this->secret);

        return $this->call('POST', '/webhook/veddi/' . $this->token, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_VEDDI_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_VEDDI_SIGNATURE' => $signature,
            'HTTP_X_VEDDI_EVENT' => json_decode($body, true)['event'],
        ], $body);
    }

    private function channel(string $funcao, string $assistant): WhatsAppChannel
    {
        $id = uniqid('acc_');

        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI, 'provider_account_id' => $id,
            'provider_token' => "token-{$id}", 'nome' => ucfirst($funcao), 'numero' => '+55479' . random_int(10000000, 99999999),
            'ativo' => true, 'funcao' => $funcao, 'assistente_nome' => $assistant,
        ]);
    }
}
