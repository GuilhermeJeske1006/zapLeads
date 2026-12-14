<?php

namespace App\Livewire\Platform;

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Tools\ApprovalService;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolExecutor;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Tenant Livewire CRUD for Integration Hub: encrypted HTTP integrations, connection tests,
 * typed tool registration, agent-tool bindings, and human approval queue for critical writes.
 */
class IntegrationsManager extends Component
{
    #[Locked]
    public Empresa $empresa;

    // Integration form
    public string $intNome = '';
    public string $intBaseUrl = '';
    public string $intAuthType = Integration::AUTH_NONE;
    public string $intAuthHeader = '';
    public string $intSecretToken = '';
    public string $intHealthPath = '/health';

    // Tool form
    public string $toolName = '';
    public string $toolDescription = '';
    public string $toolHandlerType = Tool::HANDLER_INTERNAL;
    public ?int $toolIntegrationId = null;
    public string $toolHttpMethod = 'GET';
    public string $toolHttpPath = '/';
    public string $toolInternalAction = 'search_contacts';
    public string $toolRisk = Tool::RISK_READ_ONLY;
    public string $toolInputSchemaJson = '{"type":"object","properties":{"query":{"type":"string"}},"required":["query"],"additionalProperties":false}';

    // Attachment form
    public ?int $attachAgentId = null;
    public ?int $attachToolId = null;

    public string $feedback = '';

    public function mount(Empresa $empresa): void
    {
        $this->empresa = $empresa;
    }

    public function createIntegration(): void
    {
        $this->authorizeAdmin();

        $credentials = null;
        if ($this->intAuthType === Integration::AUTH_BEARER && trim($this->intSecretToken) !== '') {
            $credentials = ['token' => trim($this->intSecretToken)];
        } elseif ($this->intAuthType === Integration::AUTH_API_KEY && trim($this->intSecretToken) !== '') {
            $credentials = ['api_key' => trim($this->intSecretToken)];
        }

        try {
            $integration = app(IntegrationHub::class)->createIntegration($this->empresa, [
                'nome' => $this->intNome,
                'base_url' => $this->intBaseUrl,
                'auth_type' => $this->intAuthType,
                'auth_header' => $this->intAuthHeader ?: null,
                'credentials' => $credentials,
                'health_path' => $this->intHealthPath ?: null,
            ]);
        } catch (InvalidArgumentException $e) {
            $this->addError('intBaseUrl', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'integration.created',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'integration',
            targetId: $integration->id,
            context: ['nome' => $integration->nome, 'auth_type' => $integration->auth_type],
        );

        $this->reset('intNome', 'intBaseUrl', 'intAuthHeader', 'intSecretToken');
        $this->intAuthType = Integration::AUTH_NONE;
        $this->intHealthPath = '/health';
        $this->feedback = "Integração '{$integration->nome}' cadastrada com credenciais criptografadas.";
    }

    public function testIntegration(int $integrationId): void
    {
        $this->authorizeAdmin();
        $integration = $this->empresa->integrations()->findOrFail($integrationId);
        $result = app(IntegrationHub::class)->testConnection($integration);
        $this->feedback = $result['ok']
            ? "Conexão OK (HTTP {$result['status']}) para '{$integration->nome}'."
            : "Falha no teste de '{$integration->nome}': {$result['error']}";
    }

    public function registerTool(): void
    {
        $this->authorizeAdmin();
        $schema = json_decode($this->toolInputSchemaJson, true);
        if (!is_array($schema)) {
            $this->addError('toolInputSchemaJson', 'JSON Schema inválido.');

            return;
        }

        $operation = $this->toolHandlerType === Tool::HANDLER_HTTP
            ? ['method' => $this->toolHttpMethod, 'path' => $this->toolHttpPath]
            : ['action' => $this->toolInternalAction];

        try {
            $tool = app(IntegrationHub::class)->registerTool($this->empresa, [
                'name' => $this->toolName,
                'description' => $this->toolDescription,
                'handler_type' => $this->toolHandlerType,
                'integration_id' => $this->toolHandlerType === Tool::HANDLER_HTTP ? $this->toolIntegrationId : null,
                'operation' => $operation,
                'input_schema' => $schema,
                'risk' => $this->toolRisk,
            ]);
        } catch (InvalidArgumentException $e) {
            $this->addError('toolName', $e->getMessage());

            return;
        }

        $this->reset('toolName', 'toolDescription');
        $this->feedback = "Ferramenta '{$tool->name}' registrada.";
    }

    public function attachTool(): void
    {
        $this->authorizeAdmin();
        if (!$this->attachAgentId || !$this->attachToolId) {
            return;
        }
        $agent = $this->empresa->agents()->findOrFail($this->attachAgentId);
        $tool = $this->empresa->tools()->findOrFail($this->attachToolId);

        app(IntegrationHub::class)->attachToAgent($agent, $tool);
        $this->feedback = "Ferramenta '{$tool->name}' vinculada ao agente '{$agent->nome}'.";
    }

    public function toggleIntegration(int $integrationId): void
    {
        $this->authorizeAdmin();
        $integration = $this->empresa->integrations()->findOrFail($integrationId);
        $integration->update(['ativo' => !$integration->ativo]);
        $this->feedback = $integration->ativo ? "Integração '{$integration->nome}' ativada." : "Integração '{$integration->nome}' pausada.";
    }

    public function toggleTool(int $toolId): void
    {
        $this->authorizeAdmin();
        $tool = $this->empresa->tools()->findOrFail($toolId);
        $tool->update(['ativo' => !$tool->ativo]);
        $this->feedback = $tool->ativo ? "Ferramenta '{$tool->name}' ativada." : "Ferramenta '{$tool->name}' pausada.";
    }

    public function detachTool(int $agentId, int $toolId): void
    {
        $this->authorizeAdmin();
        \Illuminate\Support\Facades\DB::table('agent_tools')
            ->where('empresa_id', $this->empresa->id)
            ->where('agent_id', $agentId)
            ->where('tool_id', $toolId)
            ->delete();
        $this->feedback = 'Vínculo agente-ferramenta removido.';
    }

    public function approveRequest(int $approvalId): void
    {
        $this->authorizeAdmin();
        $approval = ApprovalRequest::where('empresa_id', $this->empresa->id)->findOrFail($approvalId);

        try {
            app(ApprovalService::class)->approve($approval, auth()->user(), 'Aprovado no painel');
        } catch (InvalidArgumentException $e) {
            $this->addError('feedback', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'approval.approved',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'approval_request',
            targetId: $approval->id,
        );

        $this->feedback = "Solicitação #{$approval->id} aprovada.";
    }

    public function rejectRequest(int $approvalId): void
    {
        $this->authorizeAdmin();
        $approval = ApprovalRequest::where('empresa_id', $this->empresa->id)->findOrFail($approvalId);

        try {
            app(ApprovalService::class)->reject($approval, auth()->user(), 'Rejeitado no painel');
        } catch (InvalidArgumentException $e) {
            $this->addError('feedback', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'approval.rejected',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'approval_request',
            targetId: $approval->id,
        );

        $this->feedback = "Solicitação #{$approval->id} rejeitada.";
    }

    public function executeApprovedRequest(int $approvalId): void
    {
        $this->authorizeAdmin();
        $approval = ApprovalRequest::where('empresa_id', $this->empresa->id)->findOrFail($approvalId);

        try {
            $run = app(ToolExecutor::class)->executeApproved($approval, auth()->user());
        } catch (InvalidArgumentException $e) {
            $this->addError('feedback', $e->getMessage());

            return;
        }

        $this->feedback = "Solicitação #{$approval->id} executada (ToolRun #{$run->id}: {$run->status}).";
    }

    public function reconcileToolRun(int $toolRunId, string $outcome): void
    {
        $this->authorizeAdmin();
        $run = ToolRun::where('empresa_id', $this->empresa->id)->findOrFail($toolRunId);

        try {
            $updated = app(ToolExecutor::class)->reconcileAmbiguous($run, $outcome, auth()->user(), 'Reconciliado no painel');
        } catch (InvalidArgumentException $e) {
            $this->addError('feedback', $e->getMessage());

            return;
        }

        $this->feedback = "ToolRun #{$updated->id} reconciliado como {$updated->status}.";
    }

    private function authorizeAdmin(): void
    {
        abort_unless(app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa), 403);
    }

    public function render()
    {
        return view('livewire.platform.integrations-manager', [
            'canAdmin' => app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa),
            'integrations' => $this->empresa->integrations()->orderBy('id')->get(),
            'tools' => $this->empresa->tools()->orderBy('name')->get(),
            'agents' => $this->empresa->agents()->orderBy('nome')->get(),
            'bindings' => \Illuminate\Support\Facades\DB::table('agent_tools')
                ->join('agents', 'agents.id', '=', 'agent_tools.agent_id')
                ->join('tools', 'tools.id', '=', 'agent_tools.tool_id')
                ->where('agent_tools.empresa_id', $this->empresa->id)
                ->select('agent_tools.agent_id', 'agent_tools.tool_id', 'agents.nome as agent_nome', 'tools.name as tool_name')
                ->orderBy('agents.nome')
                ->get(),
            'approvals' => ApprovalRequest::where('empresa_id', $this->empresa->id)->latest('id')->limit(20)->get(),
            'ambiguousRuns' => ToolRun::where('empresa_id', $this->empresa->id)
                ->where('status', ToolRun::STATUS_AMBIGUOUS)
                ->latest('id')
                ->limit(20)
                ->get(),
        ]);
    }
}
