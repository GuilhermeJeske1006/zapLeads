<?php

namespace Tests\Feature\Qa;

use Anthropic\Client as AnthropicClient;
use App\Models\Lead;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\InboundMessageService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Found with the real model: the handover text replaced the answer to the contact's question. */
class LiveHandoverAnswerTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const PLAYBOOK = [
        'chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi',
        'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195',
    ];

    /** @var array<string, mixed> */
    private array $reply = [];

    /** @var list<string> the system prompts and prompts sent */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test']);
        $this->fakeWuzapi();
        $this->fakeClaude();
        $this->app->setLocale('pt_BR');
        $this->travelTo(now('America/Sao_Paulo')->setDate(2026, 12, 30)->setTime(10, 0)->utc());
    }

    public function test_the_answer_goes_before_the_handover_text(): void
    {
        [$channel, $lead] = $this->real();
        $this->reply = [
            'mensagem' => 'A equipe confirma o prazo.', 'destino' => 'vendas', 'motivo_repasse' => 'sem_fonte',
            'resposta' => 'O prazo de configuração quem confirma é a equipe, e o teste não pede cartão.',
        ];

        $this->inbound($channel, $lead, 'Qual o prazo para configurar?');

        $answer = $this->lastAnswer();
        $this->assertStringStartsWith('O prazo de configuração quem confirma é a equipe, e o teste não pede cartão.', $answer);
        $this->assertStringContainsString('wa.me/5544991886565', $answer);
        $this->assertStringNotContainsString('A equipe confirma o prazo.', $answer);
    }

    public function test_an_answer_with_an_invented_price_or_a_question_is_left_out(): void
    {
        [$channel, $lead] = $this->real();
        $this->reply = ['destino' => 'vendas', 'motivo_repasse' => 'sem_fonte', 'resposta' => 'Sai por R$59 por mês.'];
        $this->inbound($channel, $lead, 'Quanto custa o módulo de franquia?');
        $this->assertStringNotContainsString('R$59', $this->lastAnswer());
        $this->assertStringContainsString('wa.me/5544991886565', $this->lastAnswer());
    }

    public function test_without_a_handover_the_extra_answer_is_not_sent(): void
    {
        [$channel, $lead] = $this->real();
        $this->reply = ['mensagem' => 'Não precisa de cartão.', 'resposta' => 'Texto que sobrou.'];

        $this->inbound($channel, $lead, 'Precisa de cartão?');

        $this->assertSame('Não precisa de cartão.', $this->lastAnswer());
    }

    public function test_the_memory_is_told_that_our_side_is_not_the_lead_answering(): void
    {
        app(AIService::class)->resumirLead([], '[o dono] empresa: A mensalidade é R$99. [o dono] contato: ok');

        $this->assertStringContainsString('perguntar o preço não é aceitar o preço', implode(' ', $this->sent));
    }

    // Helpers

    /** @return array{0: WhatsAppChannel, 1: Lead} */
    private function real(): array
    {
        $empresa = $this->empresa(['nome' => 'Veddi', 'bot_ativo' => true, 'playbook_prospeccao' => self::PLAYBOOK]);
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa, ['estrategia' => 'direto']);
        $this->approached($lead);

        return [$channel, $lead];
    }

    private function inbound(WhatsAppChannel $channel, Lead $lead, string $text): void
    {
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, $text, uniqid('in-', true), null);
    }

    private function lastAnswer(): string
    {
        return (string) Message::where('sender', 'user')->latest('id')->firstOrFail()->message;
    }

    private function fakeClaude(): void
    {
        $handler = function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true);
            $this->sent[] = is_string($body['system'] ?? null) ? $body['system'] : json_encode($body['system'] ?? '', JSON_UNESCAPED_UNICODE);
            $schema = array_keys($body['output_config']['format']['schema']['properties'] ?? []);
            $data = in_array('etapa', $schema, true) ? $this->reply + [
                'mensagem' => 'Entendi.', 'etapa' => 'diagnostico', 'reuniao_quando' => null,
                'dor_confirmada' => false, 'dificuldade' => '', 'modulo' => '', 'objecao' => '', 'preferencia' => '',
                'proximo_passo' => '', 'destino' => 'nenhum', 'motivo_repasse' => 'nenhum', 'intencao_incerta' => false, 'resposta' => '',
            ] : ['intencao' => 'other'];

            return new FulfilledPromise(new Response(200, ['content-type' => 'application/json'], json_encode([
                'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => [['type' => 'text', 'text' => json_encode($data)]],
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
