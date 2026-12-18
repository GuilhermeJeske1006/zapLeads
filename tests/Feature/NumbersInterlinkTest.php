<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\ReplyPlaybook;
use App\Services\WhatsApp\SenderIdentity;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The empresa's numbers work as one team: each bot knows its own number's role and assistant,
 * the other numbers in use and who speaks there, and what the contact said on them.
 */
class NumbersInterlinkTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    private Empresa $empresa;

    private WhatsAppChannel $caio;

    private WhatsAppChannel $lia;

    public function test_the_prospecting_bot_on_the_commercial_number_knows_lia_and_what_was_said_to_her(): void
    {
        $this->team();
        $lead = $this->prospect();
        $onCaio = $this->conversation($this->caio, $lead, [['user', 'Oi! Aqui é o Caio, da Veddi.'], ['lead', 'Oi Caio, já falei com a Lia ontem.']]);
        $this->conversation($this->lia, $lead, [['lead', 'Oi Lia, quero entender o cardápio digital'], ['user', 'Claro! O Caio te explica os planos.']], hoursAgo: 20, scoped: true);

        $system = ReplyPlaybook::for($onCaio)['system'];

        $this->assertStringContainsString('você é Caio, assistente virtual da equipe comercial de Veddi neste número', $system);
        $this->assertStringContainsString('NUMEROS_DA_EMPRESA', $system);
        $this->assertStringContainsString('este é o número comercial: prospecção e vendas', $system);
        $this->assertStringContainsString('{"assistente":"Lia","canal":"Atendimento Veddi","funcao":"número oficial: atendimento a clientes, suporte, pós-venda e financeiro"}', $system);
        $this->assertStringContainsString('pelo número oficial "Atendimento Veddi" (assistente Lia)', $system);
        $this->assertStringContainsString('contato: Oi Lia, quero entender o cardápio digital', $system);
        $this->assertNoPhonesOrOutsiders($system);
    }

    public function test_the_official_number_speaks_as_lia_and_knows_caio_and_his_conversation(): void
    {
        $this->team();
        $lead = $this->prospect();
        $this->conversation($this->caio, $lead, [['user', 'Oi! Aqui é o Caio, da Veddi.'], ['lead', 'Me manda o preço do plano anual']], hoursAgo: 5);
        $onLia = $this->conversation($this->lia, $lead, [['lead', 'Oi, o Caio me passou esse número']], scoped: true);

        $system = ReplyPlaybook::for($onLia)['system'];

        $this->assertStringContainsString('você é Lia, assistente virtual da equipe de Veddi neste número', $system);
        $this->assertStringContainsString('este é o número oficial: atendimento a clientes', $system);
        $this->assertStringContainsString('{"assistente":"Caio","canal":"Prospecção Veddi","funcao":"número comercial: prospecção e vendas"}', $system);
        $this->assertStringContainsString('pelo número comercial "Prospecção Veddi" (assistente Caio)', $system);
        $this->assertStringContainsString('contato: Me manda o preço do plano anual', $system);
        $this->assertNoPhonesOrOutsiders($system);
    }

    public function test_the_support_agent_answers_as_the_numbers_assistant_with_the_team_and_the_history(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeClaude([$this->answer(['mensagem' => 'Oi! Aqui é a Lia. Vi que você falou com o Caio.', 'precisa_humano' => false])]);
        $this->team(['agent_engine_ativo' => true]);
        $service = app(AgentService::class);
        $agent = $service->create($this->empresa, 'Atendimento', ['instrucoes' => 'Você é Alex, do atendimento da Veddi.']);
        $service->publish($agent);

        // A customer (never prospected) who first wrote to the commercial number.
        $customer = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria Forno', 'telefone' => '+55 47 98888-7777', 'source' => 'catalogo']);
        $this->conversation($this->caio, $customer, [['lead', 'Quanto custa o plano com delivery?'], ['user', 'O plano Delivery sai no site, te mando os detalhes.']], hoursAgo: 3);
        $onLia = $this->conversation($this->lia, $customer, [['lead', 'Oi, assinei ontem e preciso de ajuda']], scoped: true);

        app(AgentEngine::class)->reply($onLia, 'Oi, assinei ontem e preciso de ajuda');

        $system = $this->sentBody()['system'];
        $this->assertStringContainsString('Você é Alex', $system);
        $this->assertStringContainsString('neste número você é Lia', $system);
        $this->assertStringContainsString('Este nome vale mais que qualquer outro nome', $system);
        $this->assertStringContainsString('este é o número oficial', $system);
        $this->assertStringContainsString('"assistente":"Caio"', $system);
        $this->assertStringContainsString('HISTORICO_DO_LEAD', $system);
        $this->assertStringContainsString('pelo número comercial "Prospecção Veddi" (assistente Caio)', $system);
        $this->assertStringContainsString('contato: Quanto custa o plano com delivery?', $system);
        $this->assertNoPhonesOrOutsiders($system);
    }

    public function test_one_thread_across_numbers_marks_what_the_other_assistant_said(): void
    {
        Queue::fake();
        $this->fakeClaude([$this->answer(['leitura' => 'Curioso.', 'etapa' => 'diagnostico', 'mensagem' => 'Oi! Aqui é a Lia. Te ajudo com o cardápio.', 'reuniao_quando' => null])]);
        $this->team();
        $lead = $this->prospect();
        $inbound = app(InboundMessageService::class);

        // Caio's number: the contact answers the first message, Caio replies.
        $first = $inbound->store($this->caio, '+5547999998888', 'Oi, quero saber mais', 'wa-1', 'Sabor');
        $thread = $first->conversation;
        $thread->messages()->create(['sender' => 'user', 'message' => 'Oi! Aqui é o Caio, da Veddi.', 'type' => 'text', 'status' => 'sent', 'ai_generated' => true]);
        // Then the same person writes to Lia's number: no bot bound to a number, so the same thread.
        $second = $inbound->store($this->lia, '+5547999998888', 'Oi Lia, o Caio me falou de vocês', 'wa-2', 'Sabor');

        $this->assertSame($thread->id, $second->conversation_id);
        $this->assertSame([$this->caio->id, $this->caio->id, $this->lia->id], $thread->messages()->orderBy('id')->pluck('whatsapp_channel_id')->all());
        $thread = $thread->fresh();
        $this->assertSame($this->lia->id, $thread->whatsapp_channel_id);

        app(AIService::class)->gerarMensagem($thread);

        $body = $this->sentBody();
        $this->assertStringContainsString('você é Lia', $body['system']);
        $this->assertStringContainsString('marcadas [pelo número ...]', $body['system']);
        $conversa = $body['messages'][0]['content'];
        $this->assertStringContainsString('contato: [pelo número comercial "Prospecção Veddi" (assistente Caio)] Oi, quero saber mais', $conversa);
        $this->assertStringContainsString('empresa: [pelo número comercial "Prospecção Veddi" (assistente Caio)] Oi! Aqui é o Caio, da Veddi.', $conversa);
        $this->assertStringContainsString('contato: Oi Lia, o Caio me falou de vocês', $conversa);
        $this->assertStringNotContainsString('(assistente Lia)]', $conversa);
        $this->assertNoPhonesOrOutsiders($conversa);
    }

    public function test_the_legacy_bot_also_knows_the_team(): void
    {
        $this->fakeClaude([$this->answer('Oi! Aqui é a Lia.')]);
        $this->team();
        $onLia = Conversation::create(['empresa_id' => $this->empresa->id, 'whatsapp_channel_id' => $this->lia->id, 'telefone' => '+5547977776666', 'status' => 'active']);

        app(AIService::class)->gerarMensagem($onLia);

        $system = $this->sentBody()['system'];
        $this->assertStringContainsString('neste número você é Lia', $system);
        $this->assertStringContainsString('NUMEROS_DA_EMPRESA', $system);
        $this->assertStringContainsString('"assistente":"Caio"', $system);
    }

    public function test_the_team_lists_only_this_empresas_numbers_in_use(): void
    {
        $this->team();
        $teamOnCaio = SenderIdentity::teamRule($this->empresa, $this->caio);

        $this->assertStringContainsString('"assistente":"Lia"', $teamOnCaio);
        $this->assertStringNotContainsString('"assistente":"Caio"', $teamOnCaio);
        $this->assertNoPhonesOrOutsiders($teamOnCaio);
        // Without a channel (e.g. a conversation that never had one) every number in use is listed.
        $this->assertStringContainsString('"assistente":"Caio"', SenderIdentity::teamRule($this->empresa, null));

        // Alone, a number has no team to describe.
        $solo = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Solo']);
        $only = $this->channel($solo, 'Único', 'comercial', 'Rui');
        $this->assertNull(SenderIdentity::teamRule($solo, $only));

        // A number without an assistant is still listed, by name and role.
        $this->lia->update(['assistente_nome' => null]);
        $this->assertStringContainsString('{"canal":"Atendimento Veddi","funcao":"número oficial', SenderIdentity::teamRule($this->empresa, $this->caio));
    }

    private function assertNoPhonesOrOutsiders(string $text): void
    {
        foreach ([$this->caio->numero, $this->lia->numero, '5547900000003', 'Bia', 'Zed', 'wa.me'] as $absent) {
            $this->assertStringNotContainsString($absent, $text);
        }
        $this->assertStringNotContainsString(ltrim($this->caio->numero, '+'), $text);
        $this->assertStringNotContainsString(ltrim($this->lia->numero, '+'), $text);
    }

    /** Caio (commercial) and Lia (official) in use, plus an inactive number and another empresa's. */
    private function team(array $empresaOverrides = []): void
    {
        $this->empresa = Empresa::create(array_merge([
            'user_id' => User::factory()->create(['onboarding_completed_at' => now()])->id,
            'nome' => 'Veddi',
            'bot_ativo' => true,
        ], $empresaOverrides));

        $this->caio = $this->channel($this->empresa, 'Prospecção Veddi', 'comercial', 'Caio', '+5547900000001', default: true);
        $this->lia = $this->channel($this->empresa, 'Atendimento Veddi', 'oficial', 'Lia', '+5547900000002');
        $this->channel($this->empresa, 'Número antigo', 'comercial', 'Bia', '+5547900000003', ativo: false);

        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $this->channel($other, 'Outra empresa', 'oficial', 'Zed', '+5547900000004');
    }

    private function channel(Empresa $empresa, string $nome, string $funcao, ?string $assistente, ?string $numero = null, bool $ativo = true, bool $default = false): WhatsAppChannel
    {
        static $seq = 0;
        $seq++;

        return WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => "inst_{$seq}",
            'provider_token' => "tok_{$seq}",
            'nome' => $nome,
            'funcao' => $funcao,
            'assistente_nome' => $assistente,
            'numero' => $numero ?? '+55479100' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT),
            'is_default' => $default,
            'ativo' => $ativo,
        ]);
    }

    /** A restaurant Caio already wrote to. */
    private function prospect(): Lead
    {
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Restaurante Sabor', 'telefone' => '+55 47 99999-8888', 'status' => 'respondeu', 'source' => 'internet']);
        OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'status' => 'sent', 'etapa' => 0, 'texto_final' => 'Oi! Vocês já têm cardápio digital?']);

        return $lead;
    }

    /** @param list<array{0: string, 1: string}> $messages [sender, text] */
    private function conversation(WhatsAppChannel $channel, Lead $lead, array $messages, int $hoursAgo = 0, bool $scoped = false): Conversation
    {
        // A number with its own bot keeps its own thread (channel_scope_id); otherwise one thread per contact.
        $conversation = Conversation::create([
            'empresa_id' => $this->empresa->id,
            'channel_scope_id' => $scoped ? $channel->id : 0,
            'whatsapp_channel_id' => $channel->id,
            'lead_id' => $lead->id,
            'telefone' => $lead->telefone_e164,
            'status' => 'active',
            'last_message_at' => now()->subHours($hoursAgo),
        ]);
        foreach ($messages as [$sender, $text]) {
            $conversation->messages()->create(['sender' => $sender, 'message' => $text, 'type' => 'text', 'status' => 'delivered']);
        }

        return $conversation->fresh();
    }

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
