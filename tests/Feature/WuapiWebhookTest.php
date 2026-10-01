<?php

namespace Tests\Feature;

use App\Events\MessageStatusUpdated;
use App\Events\NewMessageReceived;
use App\Http\Middleware\ValidateWuapiSignature;
use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Notifications\ProspectingPaused;
use App\Services\WhatsApp\WuapiEventHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class WuapiWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private WhatsAppChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        // The inbound processing (opt-out, bot) runs; the bot's reply is only recorded.
        Queue::fake([AutoRespondJob::class]);
        Event::fake([NewMessageReceived::class, MessageStatusUpdated::class]);
        $this->fakeWuapi();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $this->channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'wuapi_account_id' => 'acc_1', 'nome' => 'Vendas',
            'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
    }

    // Signature

    public function test_unsigned_or_wrongly_signed_events_are_refused(): void
    {
        $raw = json_encode($this->event('message.received', $this->inbound()));
        $t = now()->getTimestamp();

        $this->call('POST', route('webhook.wuapi'), [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)->assertStatus(400);
        $this->postEvent($this->event('message.received', $this->inbound()), secret: 'whsec_other')->assertStatus(400);
        $this->call('POST', route('webhook.wuapi'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_WUAPI_SIGNATURE' => "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$raw}tampered", 'whsec_test'),
        ], $raw)->assertStatus(400);

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_old_or_future_signatures_are_refused(): void
    {
        $this->postEvent($this->event('message.received', $this->inbound()), timestamp: now()->getTimestamp() - 301)->assertStatus(400);
        $this->postEvent($this->event('message.received', $this->inbound()), timestamp: now()->getTimestamp() + 301)->assertStatus(400);
        $this->postEvent($this->event('message.received', $this->inbound()), timestamp: now()->getTimestamp() - 290)->assertNoContent();

        $this->assertDatabaseCount('messages', 1);
    }

    public function test_without_a_configured_secret_nothing_is_accepted(): void
    {
        config(['services.wuapi.webhook_secret' => '']);

        $this->postEvent($this->event('message.received', $this->inbound()), secret: '')->assertStatus(400);

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_any_matching_v1_signature_is_accepted(): void
    {
        $t = 1_727_136_000;
        $good = hash_hmac('sha256', "{$t}.{}", 'whsec_test');

        $this->assertTrue(ValidateWuapiSignature::verify('{}', "t={$t},v1=deadbeef,v1={$good}", 'whsec_test', $t));
        $this->assertFalse(ValidateWuapiSignature::verify('{}', "t={$t}", 'whsec_test', $t));
        $this->assertFalse(ValidateWuapiSignature::verify('{}', "v1={$good}", 'whsec_test', $t));
    }

    // Delivery

    public function test_a_repeated_delivery_is_handled_once(): void
    {
        $event = $this->event('message.received', $this->inbound());

        $this->postEvent($event)->assertNoContent();
        $this->postEvent($event)->assertNoContent();

        $this->assertDatabaseCount('messages', 1);
    }

    public function test_a_delivery_that_failed_runs_again_on_the_retry(): void
    {
        $event = $this->event('message.received', $this->inbound());
        $failing = Mockery::mock(WuapiEventHandler::class);
        $failing->shouldReceive('handle')->once()->andThrow(new RuntimeException('database down'));
        $this->app->instance(WuapiEventHandler::class, $failing);

        $this->postEvent($event)->assertStatus(500);

        $this->app->forgetInstance(WuapiEventHandler::class);
        $this->postEvent($event)->assertNoContent();
        $this->assertDatabaseCount('messages', 1);
    }

    // Inbound

    public function test_inbound_message_opens_the_conversation_and_credits_the_reply(): void
    {
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '(47) 99280-1006', 'status' => 'abordado']);

        $this->postEvent($this->event('message.received', $this->inbound(['id' => 'wmsg_in_1'])))->assertNoContent();

        $conversation = Conversation::sole();
        $this->assertSame(['+5547992801006', 'Carla', $this->channel->id, 1], [
            $conversation->telefone_e164, $conversation->nome_contato, $conversation->whatsapp_channel_id, $conversation->unread_count,
        ]);
        $this->assertNotNull($conversation->last_inbound_at);
        $message = Message::sole();
        $this->assertSame(['lead', 'Oi, quanto custa?', 'delivered', 'wmsg_in_1'], [$message->sender, $message->message, $message->status, $message->provider_message_id]);
        $this->assertSame('respondeu', $lead->fresh()->status);
        Event::assertDispatched(NewMessageReceived::class);
    }

    public function test_brazilian_mobile_without_the_ninth_digit_lands_on_the_same_conversation(): void
    {
        Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547992801006', 'whatsapp_channel_id' => $this->channel->id, 'status' => 'active']);

        $this->postEvent($this->event('message.received', $this->inbound(['from' => '+554792801006'])))->assertNoContent();

        $this->assertSame(1, Conversation::sole()->unread_count);
    }

    public function test_hidden_number_keeps_its_id_and_its_conversation(): void
    {
        $this->postEvent($this->event('message.received', $this->inbound(['from' => 'lid:201843727138927', 'chatId' => 'lid:201843727138927'])))->assertNoContent();
        $this->postEvent($this->event('message.received', $this->inbound(['from' => 'lid:201843727138927', 'text' => 'Alô?'])))->assertNoContent();

        $conversation = Conversation::sole();
        $this->assertSame(['lid:201843727138927', null], [$conversation->telefone, $conversation->telefone_e164]);
        $this->assertSame(2, $conversation->messages()->count());
    }

    public function test_media_without_caption_shows_what_it_was_in_the_empresa_language(): void
    {
        $this->postEvent($this->event('message.received', $this->inbound(['type' => 'image', 'text' => null])))->assertNoContent();
        $this->empresa->update(['locale' => 'es']);
        $this->postEvent($this->event('message.received', $this->inbound(['type' => 'voice', 'text' => null])))->assertNoContent();
        $this->postEvent($this->event('message.received', $this->inbound(['type' => 'image', 'text' => 'Esse modelo'])))->assertNoContent();

        $this->assertSame(['[imagem]', '[audio]', 'Esse modelo'], Message::orderBy('id')->pluck('message')->all());
    }

    public function test_reactions_groups_history_and_outbound_copies_are_not_inbound_messages(): void
    {
        $this->postEvent($this->event('message.received', $this->inbound(['type' => 'reaction', 'text' => '👍'])))->assertNoContent();
        $this->postEvent($this->event('message.received', $this->inbound(['chatType' => 'group', 'chatId' => '120363041234567890@g.us'])))->assertNoContent();
        $this->postEvent($this->event('message.received', $this->inbound(['source' => 'history'])))->assertNoContent();
        $this->postEvent($this->event('message.received', $this->inbound(['direction' => 'outbound'])))->assertNoContent();

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_message_to_an_account_without_channel_is_dropped(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        WhatsAppChannel::create(['empresa_id' => $other->id, 'provider' => 'twilio', 'nome' => 'Antigo', 'numero' => '+5547900000001', 'ativo' => true]);

        $this->postEvent($this->event('message.received', $this->inbound(['accountId' => 'acc_unknown'])))->assertNoContent();

        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_opt_out_is_confirmed_through_wuapi_and_stops_the_bot(): void
    {
        $this->empresa->update(['bot_ativo' => true]);
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '(47) 99280-1006']);

        $this->postEvent($this->event('message.received', $this->inbound(['text' => 'SAIR'])))->assertNoContent();

        $this->assertTrue($lead->fresh()->isOptedOut());
        $this->assertSame('blocked', Conversation::sole()->status);
        Http::assertSent(fn (Request $request) => $request['accountId'] === 'acc_1'
            && $request['to'] === '+5547992801006'
            && $request['text'] === __('messages.opt_out_confirmation'));
        Queue::assertNotPushed(AutoRespondJob::class);
    }

    public function test_bot_answers_a_regular_message(): void
    {
        $this->empresa->update(['bot_ativo' => true]);

        $this->postEvent($this->event('message.received', $this->inbound()))->assertNoContent();

        Queue::assertPushed(AutoRespondJob::class, 1);
    }

    // Delivery status

    public function test_status_moves_forward_and_never_back(): void
    {
        $message = $this->outbound(['provider_message_id' => 'wmsg_out_1']);

        foreach (['sent', 'delivered', 'read', 'delivered'] as $status) {
            $this->postEvent($this->event("message.{$status}", $this->outboundObject($message, $status)))->assertNoContent();
        }

        $this->assertSame('read', $message->fresh()->status);
        Event::assertDispatchedTimes(MessageStatusUpdated::class, 3);
    }

    public function test_status_arriving_before_the_job_stored_the_id_finds_the_message_by_metadata(): void
    {
        $message = $this->outbound();

        $this->postEvent($this->event('message.sent', $this->outboundObject($message, 'sent')))->assertNoContent();

        $this->assertSame(['sent', 'wmsg_out_1'], [$message->fresh()->status, $message->fresh()->provider_message_id]);
    }

    public function test_failed_message_keeps_why(): void
    {
        $message = $this->outbound(['provider_message_id' => 'wmsg_out_1']);

        $this->postEvent($this->event('message.failed', $this->outboundObject($message, 'failed', [
            'error' => ['code' => 'not_on_whatsapp', 'message' => 'The recipient is not on WhatsApp.'],
        ])))->assertNoContent();

        $message->refresh();
        $this->assertSame(['failed', 'not_on_whatsapp'], [$message->status, $message->error_code]);
        $this->assertSame(__('messages.error_not_on_whatsapp'), $message->failureReason());
    }

    public function test_status_of_another_empresa_message_is_ignored(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $conversation = Conversation::create(['empresa_id' => $other->id, 'telefone' => '+5547911112222', 'status' => 'active']);
        $foreign = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text', 'status' => 'sending']);

        $this->postEvent($this->event('message.read', $this->outboundObject($foreign, 'read')))->assertNoContent();

        $this->assertSame(['sending', null], [$foreign->fresh()->status, $foreign->fresh()->provider_message_id]);
    }

    public function test_message_sent_from_the_phone_itself_is_ignored(): void
    {
        $this->postEvent($this->event('message.sent', [
            'object' => 'message', 'id' => 'wmsg_phone', 'accountId' => 'acc_1', 'chatType' => 'direct', 'direction' => 'outbound',
            'source' => 'phone', 'to' => '+5547992801006', 'type' => 'text', 'text' => 'Oi!', 'status' => 'sent', 'metadata' => [],
        ]))->assertNoContent();

        $this->assertDatabaseCount('messages', 0);
        Event::assertNotDispatched(MessageStatusUpdated::class);
    }

    // Accounts

    public function test_linked_account_fills_the_channel(): void
    {
        $this->channel->update(['numero' => null, 'status' => 'qr_ready']);

        $this->postEvent($this->event('account.connected', $this->account()))->assertNoContent();

        $this->channel->refresh();
        $this->assertSame(['ready', '+5547900000001', null], [$this->channel->status, $this->channel->numero, $this->channel->disconnect_reason]);
        $this->assertSame('2026-10-01 12:00:00', $this->channel->last_connected_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_qr_code_and_disconnection_are_kept_with_the_reason(): void
    {
        $this->postEvent($this->event('account.qr_code_issued', $this->account(['status' => 'qr_ready', 'phone' => null, 'updatedAt' => '2026-10-01T11:00:00.000Z'])))->assertNoContent();
        $this->assertSame('qr_ready', $this->channel->fresh()->status);

        $this->postEvent($this->event('account.disconnected', $this->account(['status' => 'disconnected', 'disconnectReason' => 'logged_out', 'updatedAt' => '2026-10-01T13:00:00.000Z'])))->assertNoContent();
        $this->assertSame(['disconnected', 'logged_out'], [$this->channel->fresh()->status, $this->channel->fresh()->disconnect_reason]);
        $this->assertFalse($this->channel->fresh()->isProspectingPaused());
    }

    public function test_an_older_account_event_arriving_late_is_ignored(): void
    {
        $this->postEvent($this->event('account.disconnected', $this->account(['status' => 'disconnected', 'disconnectReason' => 'logged_out', 'updatedAt' => '2026-10-01T13:00:00.000Z'])))->assertNoContent();
        $this->postEvent($this->event('account.connected', $this->account(['updatedAt' => '2026-10-01T12:00:00.000Z'])))->assertNoContent();

        $this->assertSame('disconnected', $this->channel->fresh()->status);
    }

    public function test_temporary_ban_pauses_prospecting_and_tells_the_owner(): void
    {
        Notification::fake();

        $this->postEvent($this->event('account.disconnected', $this->account(['status' => 'disconnected', 'disconnectReason' => 'temporary_ban'])))->assertNoContent();

        $this->assertSame('temporary_ban', $this->channel->fresh()->pausa_motivo);
        Notification::assertSentTo($this->empresa->user, ProspectingPaused::class);
    }

    public function test_account_event_of_an_unknown_account_changes_nothing(): void
    {
        $this->postEvent($this->event('account.connected', $this->account(['id' => 'acc_unknown'])))->assertNoContent();

        $this->assertNull($this->channel->fresh()->status);
    }

    private function postEvent(array $event, ?int $timestamp = null, string $secret = 'whsec_test'): TestResponse
    {
        $raw = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp ??= now()->getTimestamp();
        $signature = "t={$timestamp},v1=" . hash_hmac('sha256', "{$timestamp}.{$raw}", $secret);

        return $this->call('POST', route('webhook.wuapi'), [], [], [], [
            'CONTENT_TYPE'         => 'application/json',
            'HTTP_ACCEPT'          => 'application/json',
            'HTTP_WUAPI_SIGNATURE' => $signature,
        ], $raw);
    }

    private function event(string $type, array $object): array
    {
        return [
            'id' => 'evt_' . Str::random(16), 'object' => 'event', 'type' => $type, 'createdAt' => now()->toIso8601String(),
            'organizationId' => 'org_1', 'projectId' => null, 'data' => ['object' => $object],
        ];
    }

    private function inbound(array $overrides = []): array
    {
        return array_merge([
            'object' => 'message', 'id' => 'wmsg_in_' . Str::random(8), 'accountId' => 'acc_1',
            'chatId' => '+5547992801006', 'chatType' => 'direct', 'direction' => 'inbound', 'source' => 'contact',
            'from' => '+5547992801006', 'to' => '+5547900000001', 'profileName' => 'Carla', 'username' => null,
            'type' => 'text', 'text' => 'Oi, quanto custa?', 'media' => null, 'status' => 'received', 'error' => null, 'metadata' => [],
        ], $overrides);
    }

    private function outbound(array $attributes = []): Message
    {
        $conversation = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547992801006', 'whatsapp_channel_id' => $this->channel->id, 'status' => 'active']);

        return Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi!', 'type' => 'text', 'status' => 'sending', ...$attributes]);
    }

    private function outboundObject(Message $message, string $status, array $overrides = []): array
    {
        return array_merge([
            'object' => 'message', 'id' => 'wmsg_out_1', 'accountId' => 'acc_1', 'chatId' => '+5547992801006', 'chatType' => 'direct',
            'direction' => 'outbound', 'source' => 'api', 'from' => '+5547900000001', 'to' => '+5547992801006',
            'type' => 'text', 'text' => 'Oi!', 'status' => $status, 'error' => null,
            'metadata' => ['empresa_id' => (string) $this->empresa->id, 'message_id' => (string) $message->id],
        ], $overrides);
    }

    private function account(array $overrides = []): array
    {
        return array_merge([
            'object' => 'account', 'id' => 'acc_1', 'name' => 'Vendas', 'status' => 'ready', 'reconnecting' => false,
            'phone' => '+5547900000001', 'profileName' => 'Agenda Fácil', 'qrCodeUrl' => null, 'pairingCode' => null,
            'disconnectReason' => null, 'lastError' => null, 'linkedAt' => '2026-09-20T09:12:40.000Z',
            'lastConnectedAt' => '2026-10-01T12:00:00.000Z', 'updatedAt' => '2026-10-01T12:00:00.000Z',
        ], $overrides);
    }
}
