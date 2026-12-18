<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Livewire\Simulator\SimulatorPanel;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AgentVersion;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\ScheduledCallback;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Simulator\ProspectingSimulator;
use App\Services\Simulator\SimulatorSandbox;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class SimulatorTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const OPENING = 'Oi! Vi a Barbearia do Zé. Vocês marcam horário só pelo WhatsApp?';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/simulator-test-' . uniqid();
        config(['simulator.path' => $this->dir, 'simulator.enabled' => true, 'services.anthropic.key' => 'test']);
        $this->fakeWuzapi();
        $this->fakeClaude();
        // Livewire::test skips the web middleware that sets the locale.
        $this->app->setLocale('pt_BR');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_suite_checks_links_fallback_and_protocols_without_replacing_manual_chat(): void
    {
        $empresa = $this->empresa(['link_teste' => 'https://app.veddi.com.br/cadastro']);
        $this->channel($empresa);
        $this->actingAs($empresa->user);
        $panel = Livewire::test(SimulatorPanel::class)->call('iniciar')->assertSet('erro', null);
        $sim = app(ProspectingSimulator::class);
        $before = $sim->snapshot($empresa->id)['drafts'];
        foreach (['trial', 'purchase', 'privacy', 'outage', 'pix', 'refusal', 'auto'] as $key) {
            $panel->call('executarTeste', $key);
            $result = $panel->effects['returns'][0];
            $this->assertTrue($result['ok'], $key.json_encode($result));
        }
        $this->assertSame($before, $sim->snapshot($empresa->id)['drafts']);
        $this->assertSame([], glob($this->dir.'/qa-*'));
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('integration_events', 0);
    }

    public function test_direct_inquiry_respects_intent_and_configured_links(): void
    {
        $link = 'https://app.veddi.com.br/cadastro';
        $company = $this->empresa(['link_teste' => $link, 'link_contratacao' => 'https://user@example.org']);
        $chat = (new Conversation)->setRelation('empresa', $company)->setRelation('whatsappChannel', null);
        $actions = app(\App\Services\Prospecting\ConversationActions::class);
        $this->assertNull($actions->resolve($chat, 'Não quero testar.', null));
        $this->assertNull($actions->resolve($chat, 'E se o sistema cair?', null));
        $this->assertStringContainsString($link, $actions->resolve($chat, 'Quero testar.', null)['message']);
        $this->assertSame('negociacao', $actions->resolve($chat, 'Quero contratar.', null)['reason']);
    }

    public function test_quote_uses_saved_prices_and_rejects_ambiguous_quantities(): void
    {
        $terms = 'Plano VEDDI: R$99/mês com 1 filial; R$79/mês por filial adicional. Ativação única de R$99 após teste. Adicionais por filial/mês: PDV R$99; Fiscal R$149;';
        $company = $this->empresa(['contexto_comercial' => ['condicoes_comerciais' => $terms]]);
        $quote = app(\App\Services\Prospecting\VeddiQuote::class);
        $this->assertStringContainsString('1.001/mês', $quote->estimate($company, 'quanto para 3 lojas com pdv e fiscal em todas'));
        foreach (['-3 lojas', '2 ou 3 lojas', '3 lojas sem fiscal', '3 lojas com 2 pdv', '3 lojas com desconto'] as $input) {
            $this->assertNull($quote->estimate($company, "quanto para $input em todas"));
        }
    }

    public function test_company_journey_runs_in_the_sandbox_only(): void
    {
        $empresa = $this->empresa(['pos_venda_ativo' => false]);
        $this->channel($empresa)->update(['assistente_nome' => 'Caio']);
        $this->actingAs($empresa->user);
        $panel = Livewire::test(SimulatorPanel::class)->call('iniciar')->assertSet('erro', null);
        $sim = app(ProspectingSimulator::class);
        $panel->assertSee('Caio')->assertSee('Configuração cadastrada');
        $panel->call('enviar', $sim->snapshot($empresa->id)['drafts'][0]['id'])->assertSet('erro', null);
        $panel->assertSee('Simular início do teste')
            ->call('avancarJornada', 'order')->assertSee(__('simulator.sequence_error'));
        $this->assertFalse($sim->snapshot($empresa->id)['progress']['order']);
        foreach (['trial', 'activation', 'onboarding', 'menu', 'order', 'cancel'] as $step) {
            $panel->call('avancarJornada', $step)->assertSet('erro', null);
            $this->assertTrue($sim->snapshot($empresa->id)['progress'][$step], $step);
        }
        $progress = $sim->snapshot($empresa->id)['progress'];
        $this->assertTrue($progress['handoff']);
        $this->assertTrue($progress['welcome']);
        $this->assertTrue($progress['congrats']);
        $this->assertFalse($progress['meeting']);
        $this->assertDatabaseCount('integration_events', 0);
        $this->assertDatabaseCount('veddi_clientes', 0);
        $this->assertDatabaseCount('messages', 0);
        $this->assertFalse($empresa->fresh()->pos_venda_ativo);
        $panel->call('recomecar')->assertViewHas('estado', null);
    }

    public function test_a_whole_conversation_changes_stages_without_sending_or_touching_real_data(): void
    {
        $empresa = $this->empresa(['bot_ativo' => false]);
        $this->actingAs($empresa->user);
        $before = ['leads' => Lead::count(), 'messages' => Message::count(), 'jobs' => DB::table('jobs')->count()];

        $panel = Livewire::test(SimulatorPanel::class)->call('iniciar')->assertSet('erro', null);

        $simulator = app(ProspectingSimulator::class);
        $state = $simulator->snapshot($empresa->id);
        $this->assertSame('novo', $state['lead']['status']);
        $draft = $state['drafts'][0];
        $this->assertSame('draft', $draft['status'], (string) $draft['erro']);
        $this->assertCount(3, $draft['variantes']);

        $panel->call('enviar', $draft['id'])->assertSet('erro', null);
        $state = $simulator->snapshot($empresa->id);
        $this->assertSame('abordado', $state['lead']['status']);
        $this->assertSame('active', $state['cadence']['status']);

        $panel->call('semResposta')->assertSet('erro', null);
        $followUp = $simulator->snapshot($empresa->id)['drafts'][0];
        $this->assertSame(1, $followUp['etapa']);

        $panel->set('resposta', 'Oi! Sim, marcamos pelo WhatsApp.')->call('responder')->assertSet('erro', null);
        $state = $simulator->snapshot($empresa->id);
        $this->assertSame('respondeu', $state['lead']['status']);
        $this->assertTrue($state['progress']['assistant']);
        $this->assertSame('replied', $state['cadence']['status']);
        $this->assertSame([], $state['drafts']);
        $this->assertSame('Entendi! Como vocês organizam a agenda hoje?', collect($state['conversations'][0]['messages'])->last()['texto']);
        $this->assertContains(['tipo' => 'stage', 'dados' => ['etapa' => 'diagnostico', 'leitura' => '']], $panel->get('eventos'));

        $panel->call('responder', 'Parem de me mandar mensagem.')->assertSet('erro', null);
        $state = $simulator->snapshot($empresa->id);
        $this->assertTrue($state['lead']['opted_out']);
        $this->assertTrue($state['conversations'][0]['blocked']);
        $panel->assertDontSee('Simular início do teste')
            ->call('avancarJornada', 'trial')->assertSee(__('simulator.sequence_error'));
        $this->assertFalse($simulator->snapshot($empresa->id)['progress']['trial']);

        Http::assertNothingSent();
        $this->assertSame($before, ['leads' => Lead::count(), 'messages' => Message::count(), 'jobs' => DB::table('jobs')->count()]);
        $this->assertSame(0, Conversation::count());
        $this->assertSame(env('DB_CONNECTION', 'sqlite'), config('database.default'));
    }

    public function test_a_referred_number_becomes_the_contact_and_gets_its_own_draft(): void
    {
        $empresa = $this->empresa();
        $this->actingAs($empresa->user);

        $panel = Livewire::test(SimulatorPanel::class)->set('lead.estrategia', 'pedir_indicacao')->call('iniciar');
        $simulator = app(ProspectingSimulator::class);
        $panel->call('enviar', $simulator->snapshot($empresa->id)['drafts'][0]['id'])
            ->call('responder', 'Fala com o Carlos: 47 98888-7777')
            ->assertSet('erro', null);

        $state = $simulator->snapshot($empresa->id);
        $this->assertSame('(47) 98888-7777', collect($state['contacts'])->firstWhere('primary', true)['numero']);
        $this->assertCount(1, $state['drafts']);
        Http::assertNothingSent();
    }

    public function test_a_paused_operation_does_not_block_the_simulation(): void
    {
        $empresa = $this->empresa(['operacao_pausada_at' => now()]);
        $this->actingAs($empresa->user);

        Livewire::test(SimulatorPanel::class)->call('iniciar')->assertSet('erro', null);

        $draft = app(ProspectingSimulator::class)->snapshot($empresa->id)['drafts'][0];
        $this->assertSame('draft', $draft['status'], (string) $draft['erro']);
        $this->assertNotNull($empresa->fresh()->operacao_pausada_at);
    }

    public function test_the_screen_is_off_when_the_simulator_is_disabled(): void
    {
        config(['simulator.enabled' => false]);
        $empresa = $this->empresa();

        $this->actingAs($empresa->user)->get(route('simulador.index'))->assertNotFound();
    }

    public function test_reopening_an_old_simulation_migrates_it_without_losing_its_data(): void
    {
        $sandbox = app(SimulatorSandbox::class);
        $sandbox->create(2);
        $originalConnection = config('database.default');
        $realLeadCount = Lead::count();
        $leadId = $sandbox->run(2, function () {
            $lead = $this->lead($this->empresa());
            $this->assertSame(0, Artisan::call('migrate:rollback', [
                '--database' => 'simulador',
                '--path' => 'database/migrations/2026_12_11_000002_create_scheduled_callbacks.php',
                '--force' => true,
            ]));
            $this->assertFalse(Schema::hasTable('scheduled_callbacks'));

            return $lead->id;
        });

        $sandbox->run(2, function () use ($leadId) {
            $this->assertTrue(Schema::hasTable('scheduled_callbacks'));
            $this->assertNotNull(Lead::find($leadId));
            $this->assertSame(0, ScheduledCallback::where('conversation_id', 1)
                ->whereIn('status', ScheduledCallback::ACTIVE)->count());
        });
        $sandbox->run(2, fn () => $this->assertSame(1, Lead::count()));
        $this->assertSame($originalConnection, config('database.default'));
        $this->assertSame($realLeadCount, Lead::count());
        Http::assertNothingSent();
    }

    public function test_switched_tenant_stays_active_across_simulator_sync_jobs_and_renders(): void
    {
        $defaultEmpresa = $this->empresa(['nome' => 'Empresa Padrao']);
        $switchedEmpresa = $this->empresa(['nome' => 'GJ TECH']);
        $user = $defaultEmpresa->user;
        $user->empresas()->attach($switchedEmpresa->id, ['role' => 'admin']);

        $this->actingAs($user);
        $this->withSession(['active_tenant_id' => $switchedEmpresa->id, 'locale' => 'pt_BR']);

        // Seed a different simulation on the user's default company so any leak back to defaultEmpresa is obvious.
        $simulator = app(ProspectingSimulator::class);
        $simulator->start($defaultEmpresa, [], ['nome' => 'Lead da Empresa Padrao', 'estrategia' => 'direto'], false);

        // Hit the real Livewire HTTP update endpoint (which runs SetTenantContext + sync jobs inside SimulatorSandbox).
        $page = $this->get(route('simulador.index'))->assertOk();
        preg_match('/data-update-uri="([^"]+)"/', $page->getContent(), $uriMatch);
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $snapMatch);
        $updateUri = $uriMatch[1];
        $snapshot = html_entity_decode($snapMatch[1], ENT_QUOTES, 'UTF-8');

        $call = function (string $method, array $params = []) use ($updateUri, &$snapshot): array {
            $response = $this->withHeaders(['X-Livewire' => '1'])
                ->postJson($updateUri, [
                    '_token' => csrf_token(),
                    'components' => [[
                        'snapshot' => $snapshot,
                        'updates' => [],
                        'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
                    ]],
                ])->assertOk()->json();

            $snapshot = $response['components'][0]['snapshot'];

            return [
                'data' => json_decode($snapshot, true)['data'],
                'html' => (string) ($response['components'][0]['effects']['html'] ?? ''),
            ];
        };

        $started = $call('iniciar');
        $this->assertNull($started['data']['erro']);
        $this->assertStringNotContainsString('Lead da Empresa Padrao', $started['html']);
        $draftId = $simulator->snapshot($switchedEmpresa->id)['drafts'][0]['id'];

        $sent = $call('enviar', [$draftId]);
        $this->assertNull($sent['data']['erro']);
        $this->assertSame(ProspectingSimulator::LEAD_PHONE, $sent['data']['conversa']);
        $this->assertStringContainsString(__('simulator.reply_as'), $sent['html']);
        $this->assertStringNotContainsString('Lead da Empresa Padrao', $sent['html']);

        $replied = $call('responder', ['Quanto custa?']);
        $this->assertNull($replied['data']['erro']);
        $this->assertSame(ProspectingSimulator::LEAD_PHONE, $replied['data']['conversa']);
        $this->assertStringContainsString('Entendi! Como vocês organizam a agenda hoje?', $replied['html']);
    }

    public function test_prospecting_agent_adapter_uses_copied_published_agent_and_knowledge_base_without_pausing_for_human(): void
    {
        config(['agents.prospecting_enabled' => true]);

        // Seed an unrelated KB first so the tenant's KB ID differs from the sandbox's autoincrement ID (1).
        $otherEmpresa = $this->empresa(['nome' => 'Outra Empresa']);
        app(KnowledgeService::class)->createBase($otherEmpresa, 'Base Outra');

        $empresa = $this->empresa(['nome' => 'Veddi', 'agent_prospecting_ativo' => true, 'bot_fluxo_completo_ia' => true]);
        $knowledge = app(KnowledgeService::class);
        $kb = $knowledge->createBase($empresa, 'Tabela de Preços');
        $knowledge->ingest($kb, 'Planos Veddi', 'Plano base custa R$ 99 por mês com pedidos ilimitados e teste grátis de 7 dias.');

        $agent = Agent::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Prospecção Veddi',
            'tipo' => Agent::TIPO_PROSPECCAO,
            'ativo' => true,
        ]);
        $version = AgentVersion::create([
            'agent_id' => $agent->id,
            'empresa_id' => $empresa->id,
            'versao' => 1,
            'status' => AgentVersion::PUBLISHED,
            'published_at' => now(),
            'config' => [
                'objetivo' => 'Levar para demonstração da Veddi',
                'tom' => 'Consultivo e direto',
                'instrucoes' => 'Responder valores com clareza usando a base de conhecimento.',
                'base_conhecimento_ids' => [$kb->id],
            ],
        ]);
        $agent->update(['published_version_id' => $version->id]);

        $capturedPrompts = [];
        $this->fakeClaude(function (array $body) use (&$capturedPrompts): void {
            $capturedPrompts[] = json_encode($body, JSON_UNESCAPED_UNICODE);
        });

        $this->actingAs($empresa->user);
        $simulator = app(ProspectingSimulator::class);

        $panel = Livewire::test(SimulatorPanel::class)->call('iniciar')->assertSet('erro', null);
        $draftId = $simulator->snapshot($empresa->id)['drafts'][0]['id'];
        $panel->call('enviar', $draftId)->assertSet('erro', null);
        $panel->call('responder', 'Quanto custa o plano?')->assertSet('erro', null);

        $state = $simulator->snapshot($empresa->id);
        $this->assertFalse($state['conversations'][0]['awaiting_human']);
        $this->assertSame('bot', $state['conversations'][0]['automation_mode']);
        $this->assertSame('Entendi! Como vocês organizam a agenda hoje?', collect($state['conversations'][0]['messages'])->last()['texto']);

        $allPromptText = implode("\n", $capturedPrompts);
        $this->assertStringContainsString('Levar para demonstração da Veddi', $allPromptText);
        $this->assertStringContainsString('Plano base custa R$ 99 por mês', $allPromptText);

        app(SimulatorSandbox::class)->run($empresa->id, function () {
            $this->assertSame(1, AgentRun::where('status', AgentRun::SUCCEEDED)->count());
            $this->assertSame(0, DB::table('audit_logs')->where('action', 'agent.reply_blocked')->count());
        });
        $this->assertSame(0, AgentRun::count());
    }

    private function fakeClaude(?callable $onRequest = null): void
    {
        $handler = function (RequestInterface $request) use ($onRequest) {
            $body = json_decode((string) $request->getBody(), true);
            if ($onRequest !== null) {
                $onRequest($body);
            }
            $schema = array_keys($body['output_config']['format']['schema']['properties'] ?? []);

            $text = match (true) {
                in_array('variantes', $schema, true) => json_encode([
                    'dor_hipotese' => 'perde horário no WhatsApp',
                    'variantes'    => array_map(fn (string $angulo) => ['angulo' => $angulo, 'mensagem' => self::OPENING, 'gancho_usado' => null], \App\Services\AIService::ANGULOS),
                ]),
                in_array('etapa', $schema, true) => json_encode([
                    'mensagem' => 'Entendi! Como vocês organizam a agenda hoje?', 'etapa' => 'diagnostico',
                    'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false,
                ]),
                $schema === ['mensagem'] => json_encode(['mensagem' => 'Oi! Posso te mandar um exemplo?']),
                default        => json_encode(['opt_out' => false, 'categoria' => 'outro']),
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
}
