<?php

namespace Tests\Feature;

use App\Events\MessageStatusUpdated;
use App\Events\NewMessageReceived;
use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Notifications\ProspectingPaused;
use App\Services\WhatsApp\WuzapiEventHandler;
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

class WuzapiWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const HMAC_KEY = 'hmac-key-of-instance-7-at-least-32-characters';

    private Empresa $empresa;
    private WhatsAppChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        // The inbound processing (opt-out, bot) runs; the bot's reply is only recorded.
        Queue::fake([AutoRespondJob::class]);
        Event::fake([NewMessageReceived::class, MessageStatusUpdated::class]);
        $this->fakeWuzapi();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $this->channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => '7', 'provider_token' => 'token-7',
            'webhook_hmac_key' => self::HMAC_KEY, 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
    }

    public function test_own_profile_changes_and_own_messages_update_sender_name_only(): void
    {
        $this->postEvent(['type' => 'PushNameSetting', 'event' => ['Action' => ['name' => 'Rafael']]])->assertNoContent();
        $this->assertSame('Rafael', $this->channel->fresh()->profile_name);

        $this->postEvent($this->message(['Info' => ['IsFromMe' => true, 'PushName' => 'Mariana']]))->assertNoContent();
        $this->assertSame('Mariana', $this->channel->fresh()->profile_name);
        $this->assertDatabaseCount('messages', 0);

        $this->postEvent($this->message(['Info' => ['PushName' => 'Carla']]))->assertNoContent();
        $this->assertSame('Mariana', $this->channel->fresh()->profile_name);
    }

    // Signature

    public function test_events_not_signed_by_the_instance_are_refused(): void
    {
        $raw = json_encode($this->withInstance($this->message()));

        $this->call('POST', route('webhook.wuzapi'), [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)->assertStatus(400);
        $this->postEvent($this->message(), key: 'another-key-of-at-least-32-characters-long')->assertStatus(400);
        $this->postEvent($this->message(), instance: '8')->assertStatus(400); // unknown instance
        $this->call('POST', route('webhook.wuzapi'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $raw . ' ', self::HMAC_KEY),
        ], $raw)->assertStatus(400);

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_an_instance_without_key_accepts_nothing(): void
    {
        $this->channel->update(['webhook_hmac_key' => null]);

        $this->postEvent($this->message(), key: '')->assertStatus(400);

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_the_default_form_format_is_accepted_too(): void
    {
        $this->postEvent($this->message(), form: true)->assertNoContent();

        $this->assertSame('Oi, quanto custa?', Message::sole()->message);
    }

    // Delivery

    public function test_a_repeated_delivery_is_handled_once(): void
    {
        $event = $this->message();

        $this->postEvent($event)->assertNoContent();
        $this->postEvent($event)->assertNoContent();

        $this->assertDatabaseCount('messages', 1);
    }

    public function test_a_delivery_that_failed_runs_again_on_the_retry(): void
    {
        $event = $this->message();
        $failing = Mockery::mock(WuzapiEventHandler::class);
        $failing->shouldReceive('handle')->once()->andThrow(new RuntimeException('database down'));
        $this->app->instance(WuzapiEventHandler::class, $failing);

        $this->postEvent($event)->assertStatus(500);

        $this->app->forgetInstance(WuzapiEventHandler::class);
        $this->postEvent($event)->assertNoContent();
        $this->assertDatabaseCount('messages', 1);
    }

    // Inbound

    public function test_inbound_message_opens_the_conversation_and_credits_the_reply(): void
    {
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '(47) 99280-1006', 'status' => 'abordado']);

        $this->postEvent($this->message(['Info' => ['ID' => '3EB0IN1']]))->assertNoContent();

        $conversation = Conversation::sole();
        $this->assertSame(['+5547992801006', 'Carla', $this->channel->id, 1], [
            $conversation->telefone_e164, $conversation->nome_contato, $conversation->whatsapp_channel_id, $conversation->unread_count,
        ]);
        $message = Message::sole();
        $this->assertSame(['lead', 'Oi, quanto custa?', 'delivered', '3EB0IN1'], [$message->sender, $message->message, $message->status, $message->provider_message_id]);
        $this->assertSame('respondeu', $lead->fresh()->status);
        Event::assertDispatched(NewMessageReceived::class);
    }

    public function test_brazilian_mobile_without_the_ninth_digit_and_device_suffix_lands_on_the_same_conversation(): void
    {
        Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547992801006', 'whatsapp_channel_id' => $this->channel->id, 'status' => 'active']);

        $this->postEvent($this->message(['Info' => ['Sender' => '554792801006:12@s.whatsapp.net', 'Chat' => '554792801006@s.whatsapp.net']]))->assertNoContent();

        $this->assertSame(1, Conversation::sole()->unread_count);
    }

    public function test_hidden_number_uses_the_phone_when_whatsapp_gives_it_and_the_lid_otherwise(): void
    {
        $this->postEvent($this->message(['Info' => [
            'Chat' => '201843727138927@lid', 'Sender' => '201843727138927@lid', 'SenderAlt' => '5547992801006@s.whatsapp.net',
        ]]))->assertNoContent();
        $this->postEvent($this->message(['Info' => ['Chat' => '301843727138927@lid', 'Sender' => '301843727138927:2@lid']]))->assertNoContent();

        $this->assertSame(['+5547992801006', 'lid:301843727138927'], Conversation::orderBy('id')->pluck('telefone')->all());
        $this->assertNull(Conversation::where('telefone', 'lid:301843727138927')->value('telefone_e164'));
    }

    public function test_text_captions_and_media_show_in_the_chat(): void
    {
        $this->postEvent($this->message(['Message' => ['extendedTextMessage' => ['text' => 'Vi no site']]]))->assertNoContent();
        $this->postEvent($this->message(['Message' => ['imageMessage' => ['caption' => 'Esse modelo', 'mimetype' => 'image/jpeg']]]))->assertNoContent();
        $this->postEvent($this->message(['Message' => ['imageMessage' => ['mimetype' => 'image/jpeg']]]))->assertNoContent();
        $this->empresa->update(['locale' => 'es']);
        $this->postEvent($this->message(['Message' => ['audioMessage' => ['PTT' => true, 'seconds' => 4]]]))->assertNoContent();
        $this->postEvent($this->message(['Message' => ['senderKeyDistributionMessage' => ['groupID' => 'x']]]))->assertNoContent();

        $this->assertSame(['Vi no site', 'Esse modelo', '[imagem]', '[audio]'], Message::orderBy('id')->pluck('message')->all());
    }

    public function test_a_shared_contact_shows_its_name_and_phones(): void
    {
        $vcard = "BEGIN:VCARD\nVERSION:3.0\nFN:Carla Souza\nitem1.TEL;waid=5547996918841:+55 47 99691-8841\nEND:VCARD";

        $this->postEvent($this->message(['Message' => ['contactMessage' => ['displayName' => 'Carla', 'vcard' => $vcard]]]))->assertNoContent();
        $this->postEvent($this->message(['Message' => ['contactsArrayMessage' => ['displayName' => '2 contatos', 'contacts' => [
            ['displayName' => 'João', 'vcard' => "BEGIN:VCARD\nTEL:+55 47 98888-7777\nEND:VCARD"],
            ['displayName' => 'Sem número', 'vcard' => "BEGIN:VCARD\nFN:Ana\nEND:VCARD"],
        ]]]]))->assertNoContent();

        $this->assertSame([
            'Cartão de contato: Carla Souza — (47) 99691-8841',
            "Cartão de contato: João — (47) 98888-7777\nCartão de contato: Ana",
        ], Message::orderBy('id')->pluck('message')->all());
    }

    public function test_the_profile_name_is_kept_up_to_date_on_the_conversation(): void
    {
        $this->postEvent($this->message())->assertNoContent();
        $this->postEvent($this->message(['Info' => ['PushName' => 'Carla Souza']]))->assertNoContent();
        $this->postEvent($this->message(['Info' => ['PushName' => '']]))->assertNoContent();

        $conversation = Conversation::sole();
        $this->assertSame(['Carla', 'Carla Souza'], [$conversation->nome_contato, $conversation->perfil_nome]);
    }

    public function test_own_messages_groups_broadcasts_reactions_and_edits_are_not_inbound(): void
    {
        $this->postEvent($this->message(['Info' => ['IsFromMe' => true]]))->assertNoContent();
        $this->postEvent($this->message(['Info' => ['IsGroup' => true, 'Chat' => '120363041234567890@g.us']]))->assertNoContent();
        $this->postEvent($this->message(['Info' => ['Chat' => 'status@broadcast']]))->assertNoContent();
        $this->postEvent($this->message(['Message' => ['reactionMessage' => ['text' => '👍']]]))->assertNoContent();
        $this->postEvent($this->message(['Message' => ['protocolMessage' => ['type' => 14]]]))->assertNoContent();

        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_opt_out_is_confirmed_through_wuzapi_and_stops_the_bot(): void
    {
        $this->empresa->update(['bot_ativo' => true]);
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '(47) 99280-1006']);

        $this->postEvent($this->message(['Message' => ['conversation' => 'SAIR']]))->assertNoContent();

        $this->assertTrue($lead->fresh()->isOptedOut());
        $this->assertSame('blocked', Conversation::sole()->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/chat/send/text'
            && $request->hasHeader('Token', 'token-7')
            && $request['Phone'] === '5547992801006'
            && $request['Body'] === __('messages.opt_out_confirmation'));
        Queue::assertNotPushed(AutoRespondJob::class);
    }

    public function test_bot_answers_a_regular_message(): void
    {
        $this->empresa->update(['bot_ativo' => true]);

        $this->postEvent($this->message())->assertNoContent();

        Queue::assertPushed(AutoRespondJob::class, 1);
    }

    public function test_the_bot_waits_a_moment_before_answering(): void
    {
        config(['services.bot.reply_delay_min' => 8, 'services.bot.reply_delay_max' => 25]);
        $this->freezeSecond();
        $this->empresa->update(['bot_ativo' => true]);

        $this->postEvent($this->message())->assertNoContent();

        Queue::assertPushed(AutoRespondJob::class, fn (AutoRespondJob $job) => $job->delay->between(now()->addSeconds(8), now()->addSeconds(25)));
    }

    // Receipts

    public function test_receipts_move_our_message_forward_only(): void
    {
        $message = $this->outbound('3EB0OUT1');

        foreach (['Delivered', 'Read', 'Delivered', 'ReadSelf'] as $state) {
            $this->postEvent($this->receipt(['3EB0OUT1'], $state))->assertNoContent();
        }

        $this->assertSame('read', $message->fresh()->status);
        Event::assertDispatchedTimes(MessageStatusUpdated::class, 2);
    }

    public function test_receipt_for_another_empresa_message_is_ignored(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $conversation = Conversation::create(['empresa_id' => $other->id, 'telefone' => '+5547911112222', 'status' => 'active']);
        $foreign = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text', 'status' => 'sent', 'provider_message_id' => '3EB0OTHER']);

        $this->postEvent($this->receipt(['3EB0OTHER'], 'Read'))->assertNoContent();

        $this->assertSame('sent', $foreign->fresh()->status);
    }

    // Link

    public function test_link_events_read_the_instance_state(): void
    {
        $this->channel->update(['numero' => null, 'status' => 'qr_ready']);
        $this->fakeWuzapi(['wuzapi.test/session/status' => $this->instanceStatus(connected: true, loggedIn: true, jid: '5547900000001:3@s.whatsapp.net')]);

        $this->postEvent(['type' => 'PairSuccess', 'event' => ['ID' => '5547900000001:3@s.whatsapp.net']])->assertNoContent();

        $this->channel->refresh();
        $this->assertSame(['ready', '+5547900000001', null], [$this->channel->status, $this->channel->numero, $this->channel->disconnect_reason]);
        $this->assertNotNull($this->channel->last_connected_at);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/session/status' && $request->hasHeader('Token', 'token-7'));
    }

    public function test_logged_out_and_expired_qr_are_kept_with_the_reason(): void
    {
        $this->fakeWuzapi(['wuzapi.test/session/status' => $this->instanceStatus(connected: false, loggedIn: false)]);

        $this->postEvent(['type' => 'LoggedOut', 'event' => ['OnConnect' => false, 'Reason' => 401]])->assertNoContent();
        $this->assertSame(['disconnected', 'logged_out'], [$this->channel->fresh()->status, $this->channel->fresh()->disconnect_reason]);

        $this->postEvent(['type' => 'QRTimeout', 'event' => []])->assertNoContent();
        $this->assertSame('qr_timeout', $this->channel->fresh()->disconnect_reason);
        $this->assertFalse($this->channel->fresh()->isProspectingPaused());
    }

    public function test_temporary_ban_pauses_prospecting_and_tells_the_owner(): void
    {
        Notification::fake();
        $this->fakeWuzapi(['wuzapi.test/session/status' => Http::response(['code' => 500, 'error' => 'no session', 'success' => false], 500)]);

        $this->postEvent(['type' => 'TemporaryBan', 'event' => ['Code' => 101, 'Expire' => 3600]])->assertNoContent();

        $this->assertSame(['disconnected', 'temporary_ban', 'temporary_ban'], [$this->channel->fresh()->status, $this->channel->fresh()->disconnect_reason, $this->channel->fresh()->pausa_motivo]);
        Notification::assertSentTo($this->empresa->user, ProspectingPaused::class);
    }

    private function postEvent(array $payload, ?string $key = null, string $instance = '7', bool $form = false): TestResponse
    {
        $key ??= self::HMAC_KEY;

        if ($form) {
            $data = ['instanceName' => 'zapleads-e1', 'jsonData' => json_encode($payload), 'userID' => $instance];
            $raw = http_build_query($data);

            return $this->call('POST', route('webhook.wuzapi'), $data, [], [], [
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $raw, $key),
            ], $raw);
        }

        $raw = json_encode($this->withInstance($payload, $instance), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->call('POST', route('webhook.wuzapi'), [], [], [], array_filter([
            'CONTENT_TYPE'          => 'application/json',
            'HTTP_X_HMAC_SIGNATURE' => $key !== '' ? hash_hmac('sha256', $raw, $key) : null,
        ]), $raw);
    }

    private function withInstance(array $payload, string $instance = '7'): array
    {
        return $payload + ['userID' => $instance, 'instanceName' => 'zapleads-e1'];
    }

    /** A Message event; $overrides merge into Info and replace Message. */
    private function message(array $overrides = []): array
    {
        return ['type' => 'Message', 'event' => [
            'Info' => array_merge([
                'ID' => '3EB0IN' . Str::upper(Str::random(8)), 'Chat' => '5547992801006@s.whatsapp.net', 'Sender' => '5547992801006@s.whatsapp.net',
                'IsFromMe' => false, 'IsGroup' => false, 'PushName' => 'Carla', 'Timestamp' => '2026-10-01T12:00:00-03:00', 'Type' => 'text',
            ], $overrides['Info'] ?? []),
            'Message' => $overrides['Message'] ?? ['conversation' => 'Oi, quanto custa?'],
        ]];
    }

    private function receipt(array $ids, string $state): array
    {
        return ['type' => 'ReadReceipt', 'state' => $state, 'event' => [
            'Chat' => '5547992801006@s.whatsapp.net', 'Sender' => '5547992801006@s.whatsapp.net', 'IsFromMe' => false,
            'MessageIDs' => $ids, 'Timestamp' => '2026-10-01T12:00:00-03:00', 'Type' => $state === 'Delivered' ? '' : 'read',
        ]];
    }

    private function outbound(string $providerId): Message
    {
        $conversation = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547992801006', 'whatsapp_channel_id' => $this->channel->id, 'status' => 'active']);

        return Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi!', 'type' => 'text', 'status' => 'sent', 'provider_message_id' => $providerId]);
    }

    private function instanceStatus(bool $connected, bool $loggedIn, string $qrcode = '', string $jid = '')
    {
        return Http::response(['code' => 200, 'success' => true, 'data' => [
            'id' => '7', 'connected' => $connected, 'loggedIn' => $loggedIn, 'qrcode' => $qrcode, 'jid' => $jid,
        ]]);
    }
}
