<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\User;
use App\Services\Agents\AgentService;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolExecutor;
use App\Support\Net\DnsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class ToolPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function __construct() {}

            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_money_contract_fiscal_and_admin_tools_are_forbidden_whatever_was_chosen(): void
    {
        $empresa = $this->empresa();
        $hub = app(IntegrationHub::class);
        $integration = $hub->createIntegration($empresa, ['nome' => 'ERP', 'base_url' => 'https://erp.cliente.example']);

        $cases = [
            ['estornar_pedido', 'Estorna o pagamento do pedido', 'POST', '/orders/refund', 'dinheiro'],
            ['aplicar_desconto', 'Aplica desconto no plano', 'POST', '/quotes/discount', 'dinheiro'],
            ['gerar_cobranca', 'Gera um boleto para o cliente', 'POST', '/billing', 'dinheiro'],
            ['cadastrar_chave', 'Cadastra a chave Pix da loja', 'POST', '/settings/pix', 'dinheiro'],
            ['cancelar_assinatura', 'Cancela a assinatura do cliente', 'POST', '/subscriptions/cancel', 'contrato'],
            ['emitir_nota', 'Emite NFC-e do pedido', 'POST', '/nfce', 'fiscal'],
            ['ver_usuarios', 'Lista usuários do painel', 'GET', '/admin/users', 'admin'],
        ];

        foreach ($cases as [$name, $description, $method, $path, $kind]) {
            $tool = $hub->registerTool($empresa, [
                'name' => $name,
                'description' => $description,
                'integration_id' => $integration->id,
                'operation' => ['method' => $method, 'path' => $path],
                'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
                'risk' => $method === 'GET' ? Tool::RISK_READ_ONLY : Tool::RISK_WRITE_SAFE,
                'politica' => Tool::POLITICA_AUTO,
            ]);

            $this->assertSame($kind, $tool->forbiddenByNature(), $name);
            $this->assertSame(Tool::POLITICA_PROIBIDA, $tool->politica, $name);
            $this->assertTrue($tool->isForbidden(), $name);
        }
    }

    public function test_reading_and_ordinary_writes_stay_allowed(): void
    {
        $empresa = $this->empresa();
        $hub = app(IntegrationHub::class);
        $integration = $hub->createIntegration($empresa, ['nome' => 'ERP', 'base_url' => 'https://erp.cliente.example']);

        $read = $hub->registerTool($empresa, [
            'name' => 'consultar_fatura',
            'description' => 'Consulta a fatura do mês',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'GET', 'path' => '/invoices'],
            'input_schema' => ['type' => 'object', 'properties' => ['mes' => ['type' => 'string']]],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
        $meeting = $hub->registerTool($empresa, [
            'name' => 'cancelar_reuniao',
            'description' => 'Cancela a reunião marcada pelo contato',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'handoff'],
            'input_schema' => ['type' => 'object', 'properties' => []],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);
        $critical = $hub->registerTool($empresa, [
            'name' => 'reenviar_pedido',
            'description' => 'Reenvia o pedido ao cliente',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'POST', 'path' => '/orders/resend'],
            'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
            'risk' => Tool::RISK_WRITE_CRITICAL,
        ]);

        // A read-only internal action may mention contracts (it only reads them).
        $context = $hub->registerTool($empresa, [
            'name' => 'get_lead_context',
            'description' => 'Lê status, memória e campos personalizados (modulos_contratados, filial_veddi) do contato atual.',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'get_lead_context'],
            'input_schema' => ['type' => 'object', 'properties' => []],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
        $writer = new Tool([
            'name' => 'atualizar_campo',
            'description' => 'Atualiza modulos_contratados do contato',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'update_custom_field'],
            'risk' => Tool::RISK_READ_ONLY,
        ]);

        $this->assertSame(Tool::POLITICA_AUTO, $read->effectivePolicy());
        $this->assertSame(Tool::POLITICA_AUTO, $meeting->effectivePolicy());
        $this->assertSame(Tool::POLITICA_AUTO, $context->effectivePolicy());
        $this->assertSame('contrato', $writer->forbiddenByNature());
        $this->assertSame(Tool::POLITICA_APROVACAO, $critical->politica);
        $this->assertTrue($critical->needsApproval());

        // A chosen policy survives an edit that doesn't send it.
        $read->update(['politica' => Tool::POLITICA_APROVACAO]);
        $hub->updateTool($read, [
            'description' => 'Consulta a fatura do mês atual',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'GET', 'path' => '/invoices'],
            'input_schema' => ['type' => 'object', 'properties' => ['mes' => ['type' => 'string']]],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
        $this->assertSame(Tool::POLITICA_APROVACAO, $read->fresh()->politica);
        $this->assertTrue($read->fresh()->needsApproval());
    }

    public function test_executor_blocks_a_forbidden_tool_even_with_a_stale_row(): void
    {
        $empresa = $this->empresa();
        $hub = app(IntegrationHub::class);
        $integration = $hub->createIntegration($empresa, ['nome' => 'ERP', 'base_url' => 'https://erp.cliente.example']);
        $tool = $hub->registerTool($empresa, [
            'name' => 'estornar_pedido',
            'description' => 'Estorna o pedido',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'POST', 'path' => '/orders/refund'],
            'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);
        // A row saved before the policy existed still says "auto".
        Tool::whereKey($tool->id)->update(['politica' => Tool::POLITICA_AUTO]);

        $agent = app(AgentService::class)->create($empresa, 'Financeiro', ['instrucoes' => 'Oi']);
        $hub->attachToAgent($agent, $tool);
        Http::fake();

        $run = app(ToolExecutor::class)->execute($empresa, $agent, 'estornar_pedido', ['id' => 'P-1'], idempotencyKey: 'k-1');

        $this->assertSame(ToolRun::STATUS_BLOCKED, $run->status);
        $this->assertSame('tool_forbidden', $run->erro);
        Http::assertNothingSent();
    }

    public function test_the_tenant_never_comes_from_the_model(): void
    {
        $empresa = $this->empresa();
        $hub = app(IntegrationHub::class);
        $integration = $hub->createIntegration($empresa, ['nome' => 'ERP', 'base_url' => 'https://erp.cliente.example']);

        $this->expectException(InvalidArgumentException::class);
        $hub->registerTool($empresa, [
            'name' => 'consultar_pedidos',
            'description' => 'Lista pedidos',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'GET', 'path' => '/orders'],
            'input_schema' => ['type' => 'object', 'properties' => ['company_id' => ['type' => 'string']]],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
    }

    private function empresa(): Empresa
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        return Empresa::create(['user_id' => $user->id, 'nome' => 'Empresa ' . $user->id]);
    }
}
