<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\AutoRespondJob;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Agents\AgentService;
use App\Services\Enrichment\WebsiteContactExtractor;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Prospecting\ApproachProfile;
use App\Services\Prospecting\OutreachScheduler;
use App\Services\Prospecting\ReplyPlaybook;
use Carbon\Carbon;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VeddiHardeningAndCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function test_converted_lead_bypasses_cold_prospecting(): void
    {
        [, , $lead, $conversation] = $this->prospectedConversation();

        // While still in prospecting, ReplyPlaybook captures the conversation.
        $this->assertNotNull(ReplyPlaybook::for($conversation));

        $lead->update(['status' => 'convertido']);
        $this->assertNull(ReplyPlaybook::for($conversation->fresh()));
    }
    public function test_prospecting_agent_adapter_allows_kb_facts_through_validator_and_meters_cost(): void
    {
        $this->fakeWuzapi();
        config(['agents.prospecting_enabled' => true, 'services.bot.typing_max_seconds' => 0]);

        [$empresa, , $lead, $conversation] = $this->prospectedConversation();
        $empresa->update(['agent_prospecting_ativo' => true]);

        $kbService = app(KnowledgeService::class);
        $kb = $kbService->createBase($empresa, 'Comercial');
        $kbService->ingest($kb, 'Combo Estoque', 'O módulo Fiscal custa R$149 e o Estoque Geral fica incluso com PDV + Fiscal.');

        $agentService = app(AgentService::class);
        $agent = $agentService->create($empresa, 'Prospecção', [
            'instrucoes' => 'Responda com base na KB comercial.',
            'base_conhecimento_ids' => [$kb->id],
        ], Agent::TIPO_PROSPECCAO);
        $agentService->publish($agent);

        Message::create([
            'conversation_id' => $conversation->id,
            'sender' => 'lead',
            'message' => 'Quanto custa o módulo fiscal?',
            'type' => 'text',
            'status' => 'received',
        ]);

        // Reply cites 149 sourced ONLY from KB (not in empresa fields) — must pass OutreachMessageValidator!
        $this->fakeClaude([
            $this->answer([
                'leitura' => 'Curioso sobre preço do módulo fiscal',
                'mensagem' => 'O adicional Fiscal fica R$149 por filial, e com PDV ativo o Estoque Geral entra incluso. Vocês já emitem NFC-e hoje?',
                'etapa' => 'diagnostico',
                'reuniao_quando' => null,
                'reuniao_inicio' => null,
                'reuniao_cancelada' => false,
                'papel_declarado' => null,
                'material_id' => null,
                'retorno' => ['acao' => 'nenhuma', 'quando' => null, 'quem' => null, 'telefone' => null, 'outro_contato' => false],
            ]),
        ]);

        AutoRespondJob::dispatchSync($conversation->fresh(), 'Quanto custa o módulo fiscal?');

        $this->assertSame(1, $this->sentTextCount());
        $run = AgentRun::latest('id')->first();
        $this->assertNotNull($run);
        $this->assertSame(AgentRun::SUCCEEDED, $run->status);
        $this->assertGreaterThan(0.0, (float) $run->custo_usd);
    }

    public function test_knowledge_service_handles_ptbr_stopwords_synonyms_and_markdown_sections(): void
    {
        [$empresa] = $this->prospectedConversation();
        $kbService = app(KnowledgeService::class);
        $kb = $kbService->createBase($empresa, 'Guias Técnicos');
        $kbService->ingest($kb, 'Impressão QZ Tray', "## Configuração\nInstale o QZ Tray no computador do caixa para impressão térmica USB ou IP.\n\n## Maquininha ConnectTEF\nUse Smart POS compatível com ConnectTEF integrado ao PDV.");

        // Colloquial query "como eu faco com a impressora" should match QZ Tray via synonym + stopword removal.
        $hitsPrinter = $kbService->search($empresa, 'oi como eu faço para configurar a impressora?', [$kb->id], 2);
        $this->assertNotEmpty($hitsPrinter);
        $this->assertStringContainsString('QZ Tray', $hitsPrinter[0]['content']);

        // Colloquial query "maquininha" should match ConnectTEF / Smart POS via synonym.
        $hitsPos = $kbService->search($empresa, 'qual maquininha funciona?', [$kb->id], 2);
        $this->assertNotEmpty($hitsPos);
        $this->assertStringContainsString('ConnectTEF', $hitsPos[0]['content']);
    }

    public function test_platform_detector_and_lunch_peak_blackout_for_food_service_leads(): void
    {
        $html = '<a href="https://www.ifood.com.br/delivery/maringa/pizza-boa">Peça no iFood</a> <a href="https://pedido.anota.ai/loja/pizza-boa">Cardápio</a>';
        $detected = WebsiteContactExtractor::detectPlatforms($html);
        $this->assertEqualsCanonicalizing(['iFood', 'Anota AI'], $detected);

        [$empresa, $channel, $lead] = $this->prospectedConversation();
        $lead->update(['nome' => 'Açaíteria e Sushi Bom Sabor', 'dossie' => ['segmento' => 'acaiteria']]);

        $avoid = ApproachProfile::avoidWindows($lead);
        $this->assertSame([['11:00', '14:00']], $avoid);

        // At Tuesday 11:30 America/Sao_Paulo, food service lead must skip 11:00-14:00 lunch rush and schedule >= 14:00.
        Carbon::setTestNow(Carbon::parse('2026-12-15 11:30:00', 'America/Sao_Paulo'));
        try {
            $slot = app(OutreachScheduler::class)->nextSlot($channel, null, null, $avoid)->setTimezone('America/Sao_Paulo');
            $this->assertGreaterThanOrEqual('14:00', $slot->format('H:i'));
        } finally {
            Carbon::setTestNow();
        }
    }

    /** @return array{Empresa, WhatsAppChannel, Lead, Conversation} */
    private function prospectedConversation(): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $user->id,
            'nome' => 'Veddi Teste',
            'bot_ativo' => true,
            'timezone' => 'America/Sao_Paulo',
        ]);

        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider_account_id' => 'inst_' . $empresa->id,
            'provider_token' => 'tok_' . $empresa->id,
            'nome' => 'Principal',
            'numero' => '+5544991886565',
            'is_default' => true,
            'ativo' => true,
            'limite_diario_prospeccao' => 20,
        ]);

        $lead = Lead::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Pizzaria Central',
            'telefone' => '+5544999990001',
            'cidade' => 'Maringá',
            'source' => 'internet',
            'status' => 'abordado',
        ]);

        OutreachDraft::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $lead->id,
            'whatsapp_channel_id' => $channel->id,
            'etapa' => 0,
            'status' => 'sent',
            'angulo' => 'dor_do_segmento',
            'texto_final' => 'Oi! Tudo bem? Como vocês recebem pedidos hoje?',
            'sent_at' => now()->subDay(),
        ]);

        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $lead->id,
            'whatsapp_channel_id' => $channel->id,
            'telefone' => $lead->telefone,
            'status' => 'active',
        ]);

        return [$empresa, $channel, $lead, $conversation];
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
            'id' => 'msg_' . uniqid(),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => is_array($content) ? json_encode($content) : $content]],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ]));
    }

    private function sentTextCount(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), '/chat/send/text'))->count();
    }
}
