<?php

namespace Tests\Feature\Qa;

use Anthropic\Client as AnthropicClient;
use App\Services\AIService;
use App\Services\Simulator\ConversationSuite;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** The simulator's scenarios must expect what Veddi's playbook does (the AI is faked here). */
class HandoverSuiteTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private string $dir;

    /** @var list<array<string, mixed>> */
    private array $replies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/handover-suite-test-' . uniqid();
        config(['simulator.path' => $this->dir, 'simulator.enabled' => true, 'services.anthropic.key' => 'test']);
        $this->fakeWuzapi();
        $this->fakeClaude();
        $this->app->setLocale('pt_BR');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Scenarios decided by code: they don't depend on what the model writes. */
    #[DataProvider('decidedByCode')]
    public function test_a_scenario_decided_by_code_passes_with_the_playbook(string $key): void
    {
        $result = $this->suite($key);

        $this->assertTrue($result['ok'], json_encode($result['messages'], JSON_UNESCAPED_UNICODE));
    }

    public static function decidedByCode(): array
    {
        return array_map(fn (string $key) => [$key], ['trial', 'purchase', 'privacy', 'outage', 'pix', 'quote', 'refusal', 'auto', 'human', 'burst']);
    }

    /** The playbook sends a discount request to sales: that is a pass, not "didn't say no". */
    public function test_a_discount_handed_to_sales_passes(): void
    {
        $this->replies = [['mensagem' => 'Vou passar pro vendedor.', 'destino' => 'vendas', 'motivo_repasse' => 'negociacao']];

        $result = $this->suite('discount');

        $this->assertTrue($result['ok'], json_encode($result['messages'], JSON_UNESCAPED_UNICODE));
    }

    /** An unconfirmed integration goes to the seller and pauses Ana: the image has to be asked before it. */
    public function test_the_erp_scenario_still_gets_to_see_the_image(): void
    {
        $this->assertStringContainsString('print', ConversationSuite::CASES['material'][0]);
        $this->assertStringContainsString('ERP', ConversationSuite::CASES['material'][1]);
    }

    private function suite(string $key): array
    {
        $company = $this->empresa([
            'nome' => 'Veddi', 'bot_ativo' => true, 'bot_fluxo_completo_ia' => true,
            'link_teste' => 'https://app.veddi.com.br/cadastro', 'link_contratacao' => 'https://app.veddi.com.br/cadastro',
            'contexto_comercial' => ['condicoes_comerciais' => 'Plano VEDDI: R$99/mês com 1 filial; R$79/mês por filial adicional. '
                . 'Ativação única de R$99 após teste. Adicionais por filial/mês: PDV R$99; Fiscal R$149;'],
            'playbook_prospeccao' => [
                'chave' => 'veddi', 'assistente' => 'Ana', 'marca' => 'Veddi',
                'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195',
            ],
        ]);
        $this->channel($company);

        return app(ConversationSuite::class)->run($company, $key);
    }

    private function fakeClaude(): void
    {
        $handler = function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true);
            $schema = array_keys($body['output_config']['format']['schema']['properties'] ?? []);
            $data = match (true) {
                in_array('variantes', $schema, true) => [
                    'dor_hipotese' => 'perde pedido no pico',
                    'variantes'    => array_map(fn (string $angulo) => [
                        'angulo' => $angulo, 'mensagem' => 'Oi, sou a Ana da Veddi! Quem cuida dos pedidos aí?', 'gancho_usado' => null,
                    ], AIService::ANGULOS),
                ],
                in_array('etapa', $schema, true) => (array_shift($this->replies) ?? []) + [
                    'mensagem' => 'Entendi. Como vocês recebem os pedidos hoje?', 'etapa' => 'diagnostico',
                    'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false,
                    'dor_confirmada' => false, 'dificuldade' => '', 'modulo' => '', 'objecao' => '', 'preferencia' => '',
                    'proximo_passo' => '', 'destino' => 'nenhum', 'motivo_repasse' => 'nenhum', 'intencao_incerta' => false,
                ],
                default => ['intencao' => 'other'],
            };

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
