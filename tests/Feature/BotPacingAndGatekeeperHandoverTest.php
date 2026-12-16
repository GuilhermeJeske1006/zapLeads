<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\AutoRespondJob;
use App\Jobs\DeliverAutomatedReplyJob;
use App\Livewire\Autopilot\AutopilotPanel;
use App\Livewire\Simulator\SimulatorPanel;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\OutreachService;
use App\Services\Simulator\ProspectingSimulator;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsApp\ContactTypingTracker;
use App\Services\WhatsApp\WuzapiProvider;
use App\Services\WhatsAppService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class BotPacingAndGatekeeperHandoverTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private string $simDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->simDir = sys_get_temp_dir() . '/sim-pacing-test-' . uniqid();
        config(['simulator.path' => $this->simDir, 'simulator.enabled' => true, 'services.anthropic.key' => 'test']);
        $this->app->setLocale('pt_BR');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->simDir);
        parent::tearDown();
    }

    public function test_empresa_reply_delay_is_configurable_in_autopilot_and_used_by_inbound_service(): void
    {
        Queue::fake([AutoRespondJob::class]);
        Event::fake();
        $empresa = $this->empresa(['bot_ativo' => true]);
        $channel = $this->channel($empresa);
        $this->actingAs($empresa->user);

        // Falls back to global config when columns are null.
        $this->assertSame([
            (int) config('services.bot.reply_delay_min', 8),
            (int) config('services.bot.reply_delay_max', 25),
        ], $empresa->replyDelayRangeSeconds());

        Livewire::test(AutopilotPanel::class, ['empresa' => $empresa])
            ->set('botEsperaMin', 90)
            ->set('botEsperaMax', 120)
            ->call('salvarEsperaResposta')
            ->assertHasNoErrors();

        $empresa->refresh();
        $this->assertSame(90, $empresa->bot_espera_min_seg);
        $this->assertSame(120, $empresa->bot_espera_max_seg);
        $this->assertSame([90, 120], $empresa->replyDelayRangeSeconds());

        // Validation rejects max < min.
        Livewire::test(AutopilotPanel::class, ['empresa' => $empresa])
            ->set('botEsperaMin', 150)
            ->set('botEsperaMax', 60)
            ->call('salvarEsperaResposta')
            ->assertHasErrors(['botEsperaMax']);

        // InboundMessageService schedules AutoRespondJob using the empresa delay range.
        $before = now();
        app(InboundMessageService::class)->store($channel, '+5547992801006', 'Oi, tudo bem?', 'msg-delay-1', 'João');

        Queue::assertPushed(AutoRespondJob::class, function (AutoRespondJob $job) use ($before) {
            $delayAt = $job->delay;
            $seconds = $delayAt instanceof \DateTimeInterface
                ? $before->diffInSeconds($delayAt, false)
                : (int) $delayAt;

            return $seconds >= 88 && $seconds <= 122;
        });
    }

    public function test_wuzapi_chat_presence_tracks_typing_and_auto_respond_job_defers_while_typing(): void
    {
        $this->assertContains('ChatPresence', WuzapiProvider::EVENTS);

        $hmacKey = 'hmac-key-for-presence-test-at-least-32-chars';
        $empresa = $this->empresa(['bot_ativo' => true]);
        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider_account_id' => '99', 'provider_token' => 'tok-99',
            'webhook_hmac_key' => $hmacKey, 'nome' => 'Vendas', 'numero' => '+5547900000099', 'is_default' => true, 'ativo' => true,
        ]);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'whatsapp_channel_id' => $channel->id,
            'telefone' => '+5547992801006', 'status' => 'active', 'automation_mode' => 'bot',
        ]);
        $message = $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Oi', 'type' => 'text', 'status' => 'delivered',
        ]);

        $post = function (array $payload) use ($hmacKey) {
            $body = json_encode(['userID' => '99', 'instanceName' => 'zapleads-e99', ...$payload], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return $this->call('POST', route('webhook.wuzapi'), [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $body, $hmacKey),
            ], $body);
        };

        $tracker = app(ContactTypingTracker::class);
        $this->assertFalse($tracker->isTyping($conversation));

        // Composing event marks the contact as typing.
        $post([
            'type' => 'ChatPresence',
            'event' => [
                'Chat' => '5547992801006@s.whatsapp.net',
                'Sender' => '5547992801006@s.whatsapp.net',
                'IsFromMe' => false,
                'IsGroup' => false,
                'State' => 'composing',
            ],
        ])->assertNoContent();
        $this->assertTrue($tracker->isTyping($conversation));

        // While typing, AutoRespondJob defers instead of claiming or calling AI.
        Queue::fake([AutoRespondJob::class, DeliverAutomatedReplyJob::class]);
        $ai = Mockery::mock(AIService::class);
        $ai->shouldNotReceive('conduzirProspeccao');
        $this->app->instance(AIService::class, $ai);

        (new AutoRespondJob($conversation, 'Oi', $message->id))->handle(
            $ai,
            app(WhatsAppService::class),
            app(OutreachService::class),
            app(MeetingService::class),
            app(AvailabilityService::class),
            app(TenantContext::class),
        );

        Queue::assertPushed(AutoRespondJob::class);
        $this->assertNull($message->fresh()->automation_reply_state);

        // Paused event clears typing state.
        $post([
            'type' => 'ChatPresence',
            'event' => [
                'Chat' => '5547992801006@s.whatsapp.net',
                'Sender' => '5547992801006@s.whatsapp.net',
                'IsFromMe' => false,
                'IsGroup' => false,
                'State' => 'paused',
            ],
        ])->assertNoContent();
        $this->assertFalse($tracker->isTyping($conversation));
    }

    public function test_gatekeeper_referral_reply_with_etapa_humano_does_not_mute_bot(): void
    {
        Queue::fake([DeliverAutomatedReplyJob::class]);
        $empresa = $this->empresa(['bot_ativo' => true]);
        $channel = $this->channel($empresa);

        $lead = Lead::create([
            'empresa_id' => $empresa->id, 'nome' => 'Lux Estética', 'telefone' => '+5547992801006',
            'source' => 'internet', 'status' => 'abordado', 'estrategia' => 'pedir_indicacao',
        ]);
        OutreachDraft::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'whatsapp_channel_id' => $channel->id,
            'etapa' => 0, 'status' => 'sent', 'texto_final' => 'Oi! Quem cuida do atendimento aí na Lux?',
            'enviado_at' => now()->subMinute(),
        ]);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'whatsapp_channel_id' => $channel->id, 'lead_id' => $lead->id,
            'telefone' => '+5547992801006', 'status' => 'active', 'automation_mode' => 'bot',
            'papel_contato' => 'funcionario', 'papel_declarado' => 'funcionario',
        ]);
        $msg = $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Não sou eu quem fala sobre isso', 'type' => 'text', 'status' => 'delivered',
        ]);

        // Even if the LLM mistakenly returns etapa = 'humano' while asking for the supervisor's WhatsApp,
        // the defensive guard keeps automation_mode = 'bot' so the secretary's next message is still answered.
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'mensagem' => 'Sem problema! Se puder me passar o nome e o WhatsApp de quem cuida disso na Lux, já ajuda bastante.',
            'etapa' => 'humano',
            'papel_declarado' => 'funcionario',
            'reuniao_quando' => null,
            'reuniao_inicio' => null,
            'reuniao_cancelada' => false,
            'material_id' => null,
            'retorno' => ['acao' => 'nenhuma'],
        ]);
        $this->app->instance(AIService::class, $ai);

        (new AutoRespondJob($conversation, 'Não sou eu quem fala sobre isso', $msg->id))->handle(
            $ai,
            app(WhatsAppService::class),
            app(OutreachService::class),
            app(MeetingService::class),
            app(AvailabilityService::class),
            app(TenantContext::class),
        );

        $this->assertSame('bot', $conversation->fresh()->automation_mode);
        $this->assertTrue($conversation->fresh()->botMayReply());
        Queue::assertPushed(DeliverAutomatedReplyJob::class);

        // Genuine human request from the same gatekeeper still triggers awaiting_human handover.
        $msg2 = $conversation->messages()->create([
            'sender' => 'lead', 'message' => 'Quero falar com um atendente humano', 'type' => 'text', 'status' => 'delivered',
        ]);
        $ai2 = Mockery::mock(AIService::class);
        $ai2->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'mensagem' => 'Claro! Alguém da equipe vai te responder por aqui.',
            'etapa' => 'humano',
            'papel_declarado' => 'nenhum',
            'reuniao_quando' => null,
            'reuniao_inicio' => null,
            'reuniao_cancelada' => false,
            'material_id' => null,
            'retorno' => ['acao' => 'nenhuma'],
        ]);
        $this->app->instance(AIService::class, $ai2);

        (new AutoRespondJob($conversation, 'Quero falar com um atendente humano', $msg2->id))->handle(
            $ai2,
            app(WhatsAppService::class),
            app(OutreachService::class),
            app(MeetingService::class),
            app(AvailabilityService::class),
            app(TenantContext::class),
        );

        $this->assertSame('awaiting_human', $conversation->fresh()->automation_mode);
    }

    public function test_simulator_wait_mode_batches_messages_and_return_to_bot_resumes_paused_conversation(): void
    {
        $empresa = $this->empresa(['bot_espera_min_seg' => 45, 'bot_espera_max_seg' => 90]);
        $this->actingAs($empresa->user);
        $this->fakeWuzapi();
        $this->fakeClaude([
            'Obrigado! Pode me passar o WhatsApp da Lúcia?',
            'Perfeito, fico no aguardo!',
        ]);

        $simulator = app(ProspectingSimulator::class);
        $panel = Livewire::test(SimulatorPanel::class)
            ->assertSet('esperaSegundos', 45)
            ->call('iniciar')
            ->assertSet('erro', null);

        $draftId = $simulator->snapshot($empresa->id)['drafts'][0]['id'];
        $panel->call('enviar', $draftId)->assertSet('erro', null);

        // Sending 2 consecutive client messages with esperaSegundos > 0 holds the bot reply.
        $panel->call('enviarComoCliente', 'Oi, não sou eu que cuido disso')
            ->assertDispatched('simulator-lead-sent', seconds: 45)
            ->call('enviarComoCliente', 'Vou passar o contato pra minha supervisora a Lucia')
            ->assertSet('erro', null);

        $state = $simulator->snapshot($empresa->id);
        $this->assertTrue($state['conversations'][0]['pending_reply']);
        $this->assertCount(3, $state['conversations'][0]['messages']); // 1 opening + 2 lead messages, 0 bot reply yet

        // Triggering pending reply answers the combined burst in a single AI turn.
        $panel->call('responderPendente')->assertSet('erro', null);
        $state = $simulator->snapshot($empresa->id);
        $this->assertFalse($state['conversations'][0]['pending_reply']);
        $this->assertCount(4, $state['conversations'][0]['messages']);
        $this->assertSame('Obrigado! Pode me passar o WhatsApp da Lúcia?', collect($state['conversations'][0]['messages'])->last()['texto']);

        // Simulate awaiting_human state with a hanging lead message, then return to bot.
        app(\App\Services\Simulator\SimulatorSandbox::class)->run($empresa->id, function () {
            $conv = Conversation::firstOrFail();
            $conv->requestHuman();
            $conv->messages()->create(['sender' => 'lead', 'message' => 'Ela já vai te chamar', 'type' => 'text', 'status' => 'delivered']);
        });

        $state = $simulator->snapshot($empresa->id);
        $this->assertTrue($state['conversations'][0]['awaiting_human']);

        $panel->call('devolverAoRobo')->assertSet('erro', null);
        $state = $simulator->snapshot($empresa->id);
        $this->assertFalse($state['conversations'][0]['awaiting_human']);
        $this->assertSame('Perfeito, fico no aguardo!', collect($state['conversations'][0]['messages'])->last()['texto']);
    }

    /** @param list<string> $replies */
    private function fakeClaude(array $replies): void
    {
        $index = 0;
        $handler = function (RequestInterface $request) use ($replies, &$index) {
            $body = json_decode((string) $request->getBody(), true);
            $schema = array_keys($body['output_config']['format']['schema']['properties'] ?? []);

            $text = match (true) {
                in_array('variantes', $schema, true) => json_encode([
                    'dor_hipotese' => 'Atendimento manual',
                    'variantes' => array_map(
                        fn (string $angulo) => ['angulo' => $angulo, 'mensagem' => 'Oi! Tudo bem? Quem cuida do atendimento aí?', 'gancho_usado' => null],
                        AIService::ANGULOS,
                    ),
                ]),
                in_array('etapa', $schema, true) => json_encode([
                    'mensagem' => $replies[$index++] ?? 'Ok!',
                    'etapa' => 'abertura',
                    'papel_declarado' => 'funcionario',
                    'reuniao_quando' => null,
                    'reuniao_inicio' => null,
                    'reuniao_cancelada' => false,
                    'material_id' => null,
                    'retorno' => ['acao' => 'nenhuma'],
                ]),
                default => json_encode(['opt_out' => false, 'categoria' => 'outro']),
            };

            return new FulfilledPromise(new Response(200, ['content-type' => 'application/json'], json_encode([
                'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => [['type' => 'text', 'text' => $text]],
                'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
            ])));
        };

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => HandlerStack::create($handler)]), 'maxRetries' => 0],
        ));
    }

    private function channel(Empresa $empresa): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider_account_id' => '1', 'provider_token' => 'tok',
            'webhook_hmac_key' => str_repeat('a', 32), 'nome' => 'Principal', 'numero' => '+5547900000001',
            'is_default' => true, 'ativo' => true,
        ]);
    }
}
