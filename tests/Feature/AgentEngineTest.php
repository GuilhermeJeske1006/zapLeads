<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\AutoRespondJob;
use App\Livewire\Chat\ChatPanel;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Agents\AgentConfig;
use App\Services\Agents\AgentService;
use App\Services\InboundMessageService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class AgentEngineTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function test_prospecting_conversation_keeps_legacy_flow_even_with_agent_engine_on(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        $this->fakeClaude([$this->answer([
            'leitura' => 'Curioso.',
            'etapa' => 'descoberta',
            'mensagem' => 'Como vocês organizam os agendamentos hoje?',
            'reuniao_quando' => null,
            'reuniao_inicio' => null,
            'reuniao_cancelada' => false,
            'material_id' => null,
            'retorno' => ['acao' => 'nenhuma', 'quando' => null, 'outro_contato' => false, 'telefone' => null, 'nome' => null],
        ])]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => $conversation->telefone]);
        OutreachDraft::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => 'sent', 'etapa' => 0,
            'texto_final' => 'Oi! Tudo bem?',
        ]);

        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'INSTRUCAO_NAO_USADA_EM_PROSPECCAO']);
        $service->publish($agent);

        $conversation->messages()->create(['sender' => 'lead', 'message' => 'Me explica melhor', 'type' => 'text', 'status' => 'delivered']);
        AutoRespondJob::dispatchSync($conversation->fresh(), 'Me explica melhor');

        $this->assertSame(0, AgentRun::count());
        $this->assertStringContainsString('CONTEXTO DE PROSPECÇÃO', $this->sentBody()['system']);
        $this->assertStringNotContainsString('INSTRUCAO_NAO_USADA_EM_PROSPECCAO', $this->sentBody()['system']);
    }

    public function test_multiple_attendant_numbers_share_one_agent_without_redirecting_each_other_and_route_channel_handoff(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        Bus::fake([\App\Jobs\ProcessInboundMessageJob::class]);
        [$empresa, $legacy] = $this->customerConversation([
            'agent_engine_ativo' => true,
            'locale' => 'pt_BR',
            'whatsapp' => '+5547900009999',
            'notificar_dono_whatsapp' => false,
        ]);
        [$otherEmpresa, $otherConversation] = $this->customerConversation();
        $service = app(AgentService::class);

        $shared = $service->create($empresa, 'Atendimento Padrão', ['instrucoes' => 'Fluxo compartilhado.']);
        $finance = $service->create($empresa, 'Financeiro', ['instrucoes' => 'Boletos e notas.']);
        foreach ([$shared, $finance] as $agent) {
            $service->publish($agent);
        }

        $anaChannel = $legacy->whatsappChannel;
        $anaChannel->update([
            'nome' => 'Atendente Ana',
            'numero' => '+5547991110001',
            'agent_id' => $shared->id,
            'handoff_whatsapp' => '+5547981112222',
        ]);
        $brunoChannel = $empresa->whatsappChannels()->create([
            'nome' => 'Atendente Bruno',
            'numero' => '+5547991110002',
            'ativo' => true,
            'agent_id' => $shared->id,
            'provider_account_id' => 'bruno',
            'provider_token' => 'bruno-token',
        ]);
        $financeChannel = $empresa->whatsappChannels()->create([
            'nome' => 'Financeiro',
            'numero' => '+5547991110003',
            'ativo' => true,
            'agent_id' => $finance->id,
            'provider_account_id' => 'finance',
            'provider_token' => 'finance-token',
        ]);

        $inbound = app(InboundMessageService::class);
        $anaMsg = $inbound->store($anaChannel, '+5547995550001', 'Quero falar com humano', 'ana-in-1', 'Cliente Ana');
        $brunoMsg = $inbound->store($brunoChannel, '+5547995550002', 'Oi Bruno', 'bruno-in-1', 'Cliente Bruno');

        // Sibling channel sharing the same agent is excluded from redirect directory; different agent stays available.
        $destinations = app(\App\Services\WhatsApp\ChannelDirectory::class)->destinations($anaMsg->conversation);
        $this->assertArrayNotHasKey($brunoChannel->id, $destinations);
        $this->assertArrayHasKey($financeChannel->id, $destinations);

        // ChatPanel filters conversations by channel and ignores foreign tenant channel IDs.
        Livewire::actingAs($empresa->user)->test(ChatPanel::class)
            ->assertSee('Cliente Ana')
            ->assertSee('Cliente Bruno')
            ->set('channelFilterId', (string) $anaChannel->id)
            ->assertSee('Cliente Ana')
            ->assertDontSee('Cliente Bruno')
            ->set('channelFilterId', (string) $otherConversation->whatsapp_channel_id)
            ->assertSee('Cliente Ana')
            ->assertSee('Cliente Bruno');

        // Channel handoff alerts go to the channel's own handoff_whatsapp even when owner-wide notifications are off.
        $this->fakeClaude([
            $this->answer(['mensagem' => 'Vou chamar a Ana.', 'precisa_humano' => true, 'whatsapp_destino_id' => null]),
        ]);
        AutoRespondJob::dispatchSync($anaMsg->conversation, $anaMsg->message, $anaMsg->id);

        Http::assertSent(fn ($request) => ($request['Phone'] ?? '') === '5547981112222'
            && str_contains($request['Body'] ?? '', 'Atendimento precisa de humano'));
        Http::assertNotSent(fn ($request) => ($request['Phone'] ?? '') === '5547900009999');

        // Channel without handoff_whatsapp falls back to the owner WhatsApp when notificar_dono_whatsapp is enabled.
        $empresa->update(['notificar_dono_whatsapp' => true]);
        $this->fakeClaude([
            $this->answer(['mensagem' => 'Vou chamar o responsável.', 'precisa_humano' => true, 'whatsapp_destino_id' => null]),
        ]);
        AutoRespondJob::dispatchSync($brunoMsg->conversation, $brunoMsg->message, $brunoMsg->id);

        Http::assertSent(fn ($request) => ($request['Phone'] ?? '') === '5547900009999'
            && str_contains($request['Body'] ?? '', 'Atendimento precisa de humano'));
    }

    public function test_agent_config_validation_rejects_invalid_and_unregistered_fields(): void
    {
        foreach ([
            [],
            ['instrucoes' => '   '],
            ['instrucoes' => 'Ok', 'api_key' => 'secret'],
            ['instrucoes' => 'Ok', 'tier' => 'ultra'],
            ['instrucoes' => 'Ok', 'idioma' => 'fr'],
            ['instrucoes' => 'Ok', 'ferramentas' => ['exec_sql']],
            ['instrucoes' => 'Ok', 'base_conhecimento_ids' => [1]],
        ] as $invalid) {
            try {
                AgentConfig::normalize($invalid);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($invalid));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array{Empresa, Conversation} */
    private function customerConversation(array $empresaOverrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(array_merge([
            'user_id' => $user->id,
            'nome' => 'Empresa ' . $user->id,
            'bot_ativo' => true,
        ], $empresaOverrides));

        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider_account_id' => 'inst_' . $empresa->id,
            'provider_token' => 'tok_' . $empresa->id,
            'nome' => 'Principal',
            'numero' => '+554790000' . str_pad((string) $empresa->id, 4, '0', STR_PAD_LEFT),
            'is_default' => true,
            'ativo' => true,
        ]);

        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'whatsapp_channel_id' => $channel->id,
            'telefone' => '+5547988887777',
            'status' => 'active',
        ]);

        return [$empresa, $conversation];
    }

    /** @param array<int, Response> $responses */
    private function fakeClaude(array $responses): void
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }

    private function answer(array|string $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => is_array($content) ? json_encode($content) : $content]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ]));
    }

    private function sentBody(int $index = 0): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }
}
