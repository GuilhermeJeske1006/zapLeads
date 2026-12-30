<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\HandoffCase;
use App\Services\Handoff\HandoffService;
use App\Services\Prospecting\ProspectingPlaybook;
use App\Services\WhatsApp\ChannelDirectory;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\InboundMessageService;
use App\Services\Prospecting\LeadMemory;
use App\Services\WhatsApp\ContactTypingTracker;
use App\Services\WhatsApp\PhoneSentMessage;
use App\Services\WhatsApp\WuzapiEventHandler;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ManualInboxTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+5547992801006';
    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake()->except([\Illuminate\Broadcasting\BroadcastEvent::class]);
        $this->fakeWuzapi();
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Equipe', 'bot_ativo' => true]);
    }

    private function channel(string $role): WhatsAppChannel
    {
        return $this->empresa->whatsappChannels()->create([
            'nome' => $role, 'funcao' => $role, 'numero' => '+554799999000' . $this->empresa->whatsappChannels()->count(),
            'provider' => WhatsAppChannel::PROVIDER_WUZAPI, 'provider_account_id' => $role,
            'provider_token' => $role, 'ativo' => true, 'is_default' => true,
        ]);
    }

    public function test_same_contact_in_three_inboxes_and_repeated_provider_ids(): void
    {
        $support = $this->channel('suporte');
        $sales = $this->channel('vendas');
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Contato', 'telefone' => self::PHONE]);
        $this->assertNull($this->empresa->defaultChannel());
        $inbound = app(InboundMessageService::class);
        $phone = app(PhoneSentMessage::class);
        $first = $inbound->store($support, self::PHONE, 'Suporte', 'in', null)->conversation;
        $out = $phone->record($sales, self::PHONE, 'Vendas', 'out');
        $second = $inbound->store($sales, self::PHONE, 'Preço', 'in', null)->conversation;
        $answer = $phone->record($support, self::PHONE, 'Olá', 'out');
        $this->assertSame($first->id, $answer->conversation_id);
        $this->assertSame($second->id, $out->conversation_id);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(0, $first->fresh()->unread_count);
        $this->assertSame(1, $second->fresh()->unread_count);
        $this->assertSame('human', $second->automation_mode);
        $second->returnToBot();
        $this->assertFalse($second->fresh()->botMayReply());
        $this->assertNull($lead->fresh()->canal_responsavel_id);
        $this->assertTrue(LeadMemory::conversations($lead)->isEmpty());
        app(WuzapiEventHandler::class)->handle($support, ['type' => 'ReadReceipt', 'state' => 'Read', 'event' => ['MessageIDs' => ['out']]]);
        $this->assertSame('read', $answer->fresh()->status);
        $this->assertSame('sent', $out->fresh()->status);
        $typing = app(ContactTypingTracker::class);
        $typing->markTyping($sales, self::PHONE, true);
        $this->assertTrue($typing->isTyping($second));
        $this->assertFalse($typing->isTyping($first));
        Queue::assertNothingPushed();
        Http::assertNothingSent();

        $bot = $this->channel('comercial');
        $third = $inbound->store($bot, self::PHONE, 'Oi', 'in', null)->conversation;
        $this->assertSame(0, $third->channel_scope_id);
        $this->assertSame([$third->id], LeadMemory::conversations($lead)->pluck('id')->all());
        $this->assertSame($bot->id, $this->empresa->defaultChannel()->id);
        $inbound->store($sales, self::PHONE, 'Preço', 'in', null);
        $this->assertDatabaseCount('messages', 5);
    }

    public function test_only_a_panel_reply_goes_out_and_never_falls_back(): void
    {
        $channel = $this->channel('suporte');
        $this->channel('comercial');
        $service = app(WhatsAppService::class);
        $thread = app(InboundMessageService::class)->store($channel, self::PHONE, 'Oi', 'in', null)->conversation;
        $send = fn (?Message $message) => $service->sendTextMessage(self::PHONE, 'Olá', $this->empresa->id, $channel, $message);
        $this->assertSame('manual_channel', $send(null)['code']);
        $reply = $thread->messages()->create(['sender' => 'user', 'message' => 'Olá', 'status' => 'sending',
            'type' => 'text', 'origem' => Message::ORIGEM_PAINEL, 'automation_purpose' => 'reply']);
        $this->assertSame('manual_channel', $send($reply)['code']);
        $reply->update(['automation_purpose' => null]);
        $channel->update(['status' => 'disconnected']);
        $this->assertSame('assigned_channel_unavailable', $send($reply)['code']);
        Http::assertNothingSent();
        $channel->update(['status' => 'ready']);
        $this->assertTrue($send($reply)['success']);
        Http::assertSentCount(1);
    }

    public function test_sales_is_the_main_contact_and_support_handles_technical_cases(): void
    {
        $sales = $this->channel('vendas');
        $support = $this->channel('suporte');
        $bot = $this->channel('comercial');
        $this->artisan('prospeccao:playbook', ['empresa' => $this->empresa->id, '--ativar' => true, '--canal' => $bot->id])
            ->assertSuccessful();
        $this->empresa->refresh();
        $playbook = ProspectingPlaybook::for($this->empresa, $bot);
        $this->assertSame($sales->numero, $playbook->phone('vendas'));
        $this->assertSame($support->numero, $playbook->phone('suporte'));
        $this->assertNull(ProspectingPlaybook::for($this->empresa, $sales));
        $thread = app(InboundMessageService::class)->store($bot, self::PHONE, 'Oi', 'in', null)->conversation;
        $directory = app(ChannelDirectory::class);
        $this->assertSame($sales->id, $directory->official($this->empresa)['id']);
        $this->assertSame([$sales->id, $support->id], array_keys($directory->destinations($thread)));
        $handoff = app(HandoffService::class);
        foreach (['pedido_humano' => $sales, 'negociacao' => $sales, 'diagnostico_tecnico' => $support] as $reason => $target) {
            $case = new HandoffCase(['motivo' => $reason, 'protocolo' => 'TEST']);
            $this->assertStringContainsString('wa.me/'.ltrim($target->numero, '+'), $handoff->contactLine($case, $thread));
        }

        $this->empresa->forceFill(['playbook_prospeccao' => ['chave' => 'veddi', 'vendas_telefone' => self::PHONE]])->save();
        $sales->update(['ativo' => false]);
        $this->assertNull(ProspectingPlaybook::for($this->empresa, $bot)->phone('vendas'));
        $this->assertNull($directory->official($this->empresa));
    }

    public function test_explicit_stop_blocks_without_an_automated_confirmation(): void
    {
        $message = app(InboundMessageService::class)->store($this->channel('vendas'), self::PHONE, 'SAIR', 'stop', null);
        $this->assertSame('blocked', $message->conversation->fresh()->status);
        $this->assertDatabaseCount('messages', 1);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
