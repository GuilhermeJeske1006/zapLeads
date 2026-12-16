<?php

namespace Tests\Feature;

use App\Jobs\ProcessInboundMessageJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Livewire\WhatsAppChannels;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Enrichment\WhatsAppNumberChecker;
use App\Services\InboundMessageService;
use App\Services\Transcription\AudioTranscriber;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\SenderIdentity;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class WhatsAppCloudWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'meta-app-secret';
    private const PHONE_ID = '111222333';

    private Empresa $empresa;
    private WhatsAppChannel $cloud;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp_cloud.app_secret', self::SECRET);
        config()->set('services.whatsapp_cloud.api_version', 'v25.0');
        Http::preventStrayRequests();

        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->empresa = Empresa::create([
            'user_id' => $user->id,
            'nome' => 'Cloud Co',
            'slug' => 'cloud-co',
            'bot_ativo' => true,
            'ativo' => true,
        ]);
        $this->cloud = $this->channel(WhatsAppChannel::PROVIDER_CLOUD, self::PHONE_ID, '+5511911111111');
    }

    public function test_replies_go_to_the_international_number_or_the_business_scoped_id(): void
    {
        Http::fake(['https://graph.facebook.com/v25.0/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
        $service = app(WhatsAppService::class);

        $this->assertTrue($service->sendTextMessage('+5511988887777', 'Oi', $this->empresa->id, $this->cloud)['success']);
        Http::assertSent(fn (Request $r) => $r['to'] === '+5511988887777' && !isset($r['recipient']));

        $this->assertTrue($service->sendTextMessage('bsuid:BR.1a2B3c', 'Oi', $this->empresa->id, $this->cloud)['success']);
        Http::assertSent(fn (Request $r) => ($r['recipient'] ?? null) === 'BR.1a2B3c' && !isset($r['to']));
    }

    public function test_media_contacts_and_interactive_replies_are_not_dropped(): void
    {
        Bus::fake();

        $this->deliver([
            ['id' => 'm1', 'from' => '5511988881234', 'type' => 'image', 'image' => ['id' => '900', 'mime_type' => 'image/jpeg']],
            ['id' => 'm2', 'from' => '5511988881234', 'type' => 'document', 'document' => ['id' => '901', 'caption' => 'segue o contrato']],
            ['id' => 'm3', 'from' => '5511988881234', 'type' => 'contacts', 'contacts' => [
                ['name' => ['formatted_name' => 'Carla Souza'], 'phones' => [['phone' => '+55 47 99691-8841', 'wa_id' => '5547996918841']]],
            ]],
            ['id' => 'm4', 'from' => '5511988881234', 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'a', 'title' => 'Quero']]],
            ['id' => 'm5', 'from' => '5511988881234', 'type' => 'reaction', 'reaction' => ['message_id' => 'x', 'emoji' => '👍']],
        ])->assertStatus(204);

        $messages = Message::orderBy('id')->pluck('message', 'provider_message_id');
        $this->assertSame(['m1', 'm2', 'm3', 'm4'], $messages->keys()->all());
        $this->assertSame('[imagem]', $messages['m1']);
        $this->assertSame('segue o contrato', $messages['m2']);
        $this->assertSame('Cartão de contato: Carla Souza — (47) 99691-8841', $messages['m3']);
        $this->assertSame('Quero', $messages['m4']);
    }

    public function test_voice_note_is_downloaded_from_meta_and_transcribed_in_the_job(): void
    {
        Bus::fake();
        config()->set('transcription.provider', 'openai');
        config()->set('transcription.providers.openai.key', 'sk-test');
        $ogg = 'OggS' . str_repeat("\0", 22) . 'OpusHead' . 'OggS' . "\0\4" . pack('P', 48000 * 7) . str_repeat("\0", 12);
        $this->assertSame(7, AudioTranscriber::oggSeconds($ogg));

        Http::fake([
            'https://graph.facebook.com/v25.0/900*' => Http::response(['url' => 'https://lookaside.example/voice', 'mime_type' => 'audio/ogg', 'file_size' => strlen($ogg)]),
            'https://lookaside.example/voice' => Http::response($ogg),
            'https://api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'quero um orçamento']),
        ]);

        $this->deliver([
            ['id' => 'a1', 'from' => '5511988881234', 'type' => 'audio', 'audio' => ['id' => '900', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]],
        ])->assertStatus(204);

        $job = null;
        Bus::assertDispatched(ProcessInboundMessageJob::class, function (ProcessInboundMessageJob $dispatched) use (&$job) {
            $job = $dispatched;

            return $dispatched->audio['media_id'] === '900';
        });

        app(InboundMessageService::class)->transcribe(Message::firstOrFail(), $job->audio);

        $this->assertSame('quero um orçamento', Message::firstOrFail()->message);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v25.0/900') && $r->hasHeader('Authorization', 'Bearer token-' . self::PHONE_ID));
    }

    public function test_a_contact_with_only_a_business_scoped_id_gets_a_conversation(): void
    {
        Bus::fake();
        $userId = 'BR.' . str_repeat('a1', 40);

        $this->deliver(
            [['id' => 'b1', 'from_user_id' => $userId, 'type' => 'text', 'text' => ['body' => 'Oi']]],
            [['user_id' => $userId, 'profile' => ['name' => 'Ana']]],
        )->assertStatus(204);

        $conversation = Conversation::firstOrFail();
        $this->assertSame("bsuid:{$userId}", $conversation->telefone);
        $this->assertNull($conversation->telefone_e164);
        $this->assertSame('Ana', $conversation->perfil_nome);
    }

    public function test_a_queued_reply_to_a_business_scoped_id_is_delivered(): void
    {
        Http::fake(['https://graph.facebook.com/v25.0/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
        $conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => 'bsuid:BR.1a2B3c', 'whatsapp_channel_id' => $this->cloud->id,
        ]);
        $reply = Message::create([
            'conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text',
            'status' => 'sending', 'ai_generated' => true, 'automation_purpose' => 'reply',
        ]);

        SendWhatsAppMessageJob::dispatchSync($reply);

        $this->assertSame('sent', $reply->refresh()->status);
        Http::assertSent(fn (Request $r) => ($r['recipient'] ?? null) === 'BR.1a2B3c');
    }

    public function test_a_hidden_number_asking_to_stop_leaves_leads_without_a_phone_alone(): void
    {
        Http::fake(['https://graph.facebook.com/v25.0/*' => Http::response(['messages' => [['id' => 'wamid.bye']]])]);
        $unrelated = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Sem telefone', 'telefone' => '', 'source' => 'manual']);
        $conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => 'bsuid:BR.1a2B3c', 'whatsapp_channel_id' => $this->cloud->id,
        ]);
        $message = Message::create([
            'conversation_id' => $conversation->id, 'sender' => 'lead', 'message' => 'Sair', 'type' => 'text', 'status' => 'delivered',
        ]);

        app(InboundMessageService::class)->process($message);

        $this->assertSame('blocked', $conversation->refresh()->status);
        $this->assertNull($unrelated->refresh()->opted_out_at);
        Http::assertSent(fn (Request $r) => ($r['recipient'] ?? null) === 'BR.1a2B3c');
    }

    public function test_a_hidden_id_never_goes_out_through_the_other_api(): void
    {
        $wuzapi = $this->channel(WhatsAppChannel::PROVIDER_WUZAPI, 'inst-1', '+5511933333333');
        $service = app(WhatsAppService::class);

        $this->assertSame('invalid_phone', $service->sendTextMessage('lid:201843727138927', 'Oi', $this->empresa->id, $this->cloud)['error']);
        $this->assertFalse($service->sendTextMessage('bsuid:BR.1a2B3c', 'Oi', $this->empresa->id, $wuzapi)['success']);
    }

    public function test_a_contact_who_drops_the_number_keeps_the_conversation_and_the_block(): void
    {
        Bus::fake();
        $profile = [['wa_id' => '5511988881234', 'user_id' => 'BR.1a2B3c', 'profile' => ['name' => 'Ana']]];
        $this->deliver([['id' => 'u1', 'from' => '5511988881234', 'from_user_id' => 'BR.1a2B3c', 'type' => 'text', 'text' => ['body' => 'Oi']]], $profile);
        Conversation::firstOrFail()->update(['status' => 'blocked']);

        $this->deliver([['id' => 'u2', 'from_user_id' => 'BR.1a2B3c', 'type' => 'text', 'text' => ['body' => 'Voltei']]], $profile)->assertStatus(204);

        $this->assertSame(1, Conversation::count());
        $this->assertSame('blocked', Conversation::firstOrFail()->status);
        $this->assertSame(2, Message::count());
    }

    public function test_a_redelivered_message_is_not_saved_twice(): void
    {
        Bus::fake();
        $service = app(InboundMessageService::class);

        $first = $service->store($this->cloud, '+5511988881234', 'Oi', 'wamid.twice', 'Ana');
        $again = $service->store($this->cloud, '+5511988881234', 'Oi', 'wamid.twice', 'Ana');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, Message::count());
        $this->assertSame(1, Conversation::firstOrFail()->unread_count);
        Bus::assertDispatchedTimes(ProcessInboundMessageJob::class, 2);
    }

    public function test_a_failed_delivery_is_processed_again_when_meta_retries(): void
    {
        $calls = 0;
        $this->mock(InboundMessageService::class)->shouldReceive('store')->twice()->andReturnUsing(function () use (&$calls) {
            if (++$calls === 1) {
                throw new \RuntimeException('database is locked');
            }

            return new Message;
        });
        $messages = [['id' => 'r1', 'from' => '5511988881234', 'type' => 'text', 'text' => ['body' => 'Oi']]];

        $this->deliver($messages)->assertStatus(500);
        $this->deliver($messages)->assertStatus(204);
    }

    public function test_status_never_goes_back(): void
    {
        $conversation = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5511988881234']);
        $message = Message::create([
            'conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text',
            'status' => 'sent', 'provider_message_id' => 'wamid.s',
        ]);

        foreach (['played' => 'read', 'delivered' => 'read', 'failed' => 'read'] as $received => $expected) {
            $this->webhook([], [], [['id' => 'wamid.s', 'status' => $received]])->assertStatus(204);
            $this->assertSame($expected, $message->refresh()->status);
        }
    }

    public function test_the_reply_leaves_through_the_number_the_contact_last_wrote_to(): void
    {
        Bus::fake();
        $other = $this->channel(WhatsAppChannel::PROVIDER_CLOUD, '444555666', '+5511922222222');
        Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5511988881234', 'whatsapp_channel_id' => $other->id]);

        $this->deliver([['id' => 'c1', 'from' => '5511988881234', 'type' => 'text', 'text' => ['body' => 'Oi']]])->assertStatus(204);

        $this->assertSame($this->cloud->id, Conversation::firstOrFail()->whatsapp_channel_id);
    }

    public function test_signed_deliveries_use_separate_threads_for_department_numbers(): void
    {
        Bus::fake();
        $service = app(\App\Services\Agents\AgentService::class);
        $sales = $service->create($this->empresa, 'Vendas', ['instrucoes' => 'Atenda vendas.']);
        $support = $service->create($this->empresa, 'Suporte', ['instrucoes' => 'Atenda suporte.']);
        $service->publish($sales);
        $service->publish($support);
        $this->cloud->update(['agent_id' => $sales->id]);
        $other = $this->channel(WhatsAppChannel::PROVIDER_CLOUD, '444555666', '+5511922222222');
        $other->update(['agent_id' => $support->id]);

        $message = ['id' => 'wamid.sales', 'from' => '5511988881234', 'type' => 'text', 'text' => ['body' => 'Oi']];
        $this->deliver([$message])->assertStatus(204);
        $message['id'] = 'wamid.support';
        $this->webhook([$message], [], [], '444555666')->assertStatus(204);

        $this->assertDatabaseHas('conversations', [
            'telefone_e164' => '+5511988881234', 'channel_scope_id' => $this->cloud->id,
        ]);
        $this->assertDatabaseHas('conversations', [
            'telefone_e164' => '+5511988881234', 'channel_scope_id' => $other->id,
        ]);
        $this->assertSame(2, Conversation::count());
    }

    public function test_a_sales_image_is_uploaded_to_meta_before_it_is_sent(): void
    {
        Http::fake([
            'https://graph.facebook.com/v25.0/' . self::PHONE_ID . '/media' => Http::response(['id' => 'media-7']),
            'https://graph.facebook.com/v25.0/' . self::PHONE_ID . '/messages' => Http::response(['messages' => [['id' => 'wamid.img']]]),
        ]);

        $result = app(WhatsAppService::class)->sendImageMessage('+5511988887777', 'data:image/png;base64,' . base64_encode('png'), 'Veja', $this->empresa->id, $this->cloud);

        $this->assertTrue($result['success']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages') && $r['image'] === ['id' => 'media-7', 'caption' => 'Veja']);
    }

    public function test_the_meta_token_never_reaches_the_wuzapi_server(): void
    {
        Http::fake(['https://graph.facebook.com/v25.0/*' => Http::response(['verified_name' => 'Loja Oficial'])]);
        $wuzapi = $this->createMock(WhatsAppProvider::class);
        $wuzapi->expects($this->never())->method('getProfileName');
        $wuzapi->expects($this->never())->method('checkNumbers');
        $this->app->instance(WhatsAppProvider::class, $wuzapi);

        $this->assertSame('Loja Oficial', app(SenderIdentity::class)->name($this->empresa, $this->cloud));
        $this->cloud->update(['status' => 'ready', 'is_default' => true]);
        $this->assertSame([], app(WhatsAppNumberChecker::class)->check($this->empresa, ['+5511988887777']));
    }

    public function test_the_screen_saves_a_cloud_channel_only_when_meta_accepts_it(): void
    {
        $this->actingAs($this->empresa->user);
        Http::fake([
            'https://graph.facebook.com/v25.0/555*' => Http::response(['error' => ['code' => 190, 'message' => 'bad token']], 401),
        ]);

        $screen = Livewire::test(WhatsAppChannels::class, ['empresaId' => $this->empresa->id])
            ->call('abrirConexaoCloud')
            ->set('nome', 'Meta')
            ->set('cloudNumero', '+5511966665555')
            ->set('cloudAccessToken', 'EAA-bad')
            ->set('cloudPhoneNumberId', '555')
            ->call('conectarCloud')
            ->assertHasErrors('cloudAccessToken');

        $screen->set('cloudPhoneNumberId', self::PHONE_ID)->call('conectarCloud')->assertHasErrors('cloudPhoneNumberId');

        $this->assertSame(1, WhatsAppChannel::count());
    }

    public function test_the_screen_saves_agent_and_handoff_whatsapp_when_connecting_a_cloud_channel(): void
    {
        $this->actingAs($this->empresa->user);
        $agentService = app(\App\Services\Agents\AgentService::class);
        $agent = $agentService->create($this->empresa, 'Atendente Cloud', ['instrucoes' => 'Responda rápido.']);
        $agentService->publish($agent);

        Http::fake([
            'https://graph.facebook.com/v25.0/777*' => Http::response(['display_phone_number' => '+55 11 96666-5555']),
        ]);

        Livewire::test(WhatsAppChannels::class, ['empresaId' => $this->empresa->id])
            ->call('abrirConexaoCloud')
            ->assertSee('Atendente Cloud')
            ->set('nome', 'Atendente 2')
            ->set('cloudNumero', '+5511966665555')
            ->set('cloudAccessToken', 'EAA-good')
            ->set('cloudPhoneNumberId', '777')
            ->set('agentId', $agent->id)
            ->set('handoffWhatsapp', '123')
            ->call('conectarCloud')
            ->assertHasErrors('handoffWhatsapp')
            ->set('handoffWhatsapp', '(47) 99888-7766')
            ->call('conectarCloud')
            ->assertHasNoErrors();

        $created = WhatsAppChannel::where('provider_account_id', '777')->firstOrFail();
        $this->assertSame($agent->id, $created->agent_id);
        $this->assertSame('+5547998887766', $created->handoff_whatsapp);
    }

    private function channel(string $provider, string $accountId, string $numero): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id,
            'provider' => $provider,
            'provider_account_id' => $accountId,
            'provider_token' => "token-{$accountId}",
            'nome' => $numero,
            'numero' => $numero,
            'ativo' => true,
        ]);
    }

    private function deliver(array $messages, array $contacts = []): TestResponse
    {
        return $this->webhook($messages, $contacts, []);
    }

    /** A signed Meta delivery for the Cloud channel. */
    private function webhook(array $messages, array $contacts, array $statuses, string $phoneId = self::PHONE_ID): TestResponse
    {
        $payload = json_encode(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => $phoneId],
            'contacts' => $contacts,
            'messages' => $messages,
            'statuses' => $statuses,
        ]]]]]], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/webhook/whatsapp-cloud', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $payload, self::SECRET),
        ], $payload);
    }
}
