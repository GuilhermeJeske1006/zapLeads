<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\UsesAiBriefing;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Services\Anthropic\AnthropicKeyResolver;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Tools\ApprovalService;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolPresets;
use App\Services\Tools\ToolExecutor;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Superadmin Livewire CRUD for Integration Hub per tenant: encrypted HTTP integrations, connection tests,
 * typed tool registration, agent-tool bindings, and human approval queue for critical writes.
 */
class IntegrationsManager extends Component
{
    use UsesAiBriefing;

    #[Locked]
    public Empresa $empresa;

    // Company-specific Anthropic API key (fallback: platform ANTHROPIC_API_KEY)
    public string $anthropicApiKey = '';

    // Integration form
    public string $intNome = '';
    public string $intBaseUrl = '';
    public string $intAuthType = Integration::AUTH_NONE;
    public string $intAuthHeader = '';
    public string $intSecretToken = '';
    public string $intUsername = '';

    public function updatedIntAuthType(): void
    {
        $this->reset('intUsername', 'intSecretToken', 'intAuthHeader');
    }
    public string $intHealthPath = '/health';

    // Tool form
    public string $toolName = '';
    public string $toolDescription = '';
    public string $toolHandlerType = Tool::HANDLER_INTERNAL;
    public ?int $toolIntegrationId = null;
    public string $toolHttpMethod = 'GET';
    public string $toolMapping = '{}';
    public string $responseMapping = '{}';
    public string $sampleInput = '{}';
    public string $samplePreview = '';

    public string $toolHttpPath = '/';
    public string $toolInternalAction = 'search_contacts';
    public string $toolRisk = Tool::RISK_READ_ONLY;

    public string $toolPolitica = Tool::POLITICA_AUTO;
    public string $toolInputSchemaJson = '{"type":"object","properties":{"query":{"type":"string"}},"required":["query"],"additionalProperties":false}';

    // Attachment form
    public ?int $attachAgentId = null;
    public ?int $attachToolId = null;

    #[Locked]
    public bool $aiIntegrationDraft = false;

    #[Locked]
    public ?int $editingIntegrationId = null;

    #[Locked]
    public ?int $editingToolId = null;

    #[Locked]
    public bool $aiToolDraft = false;

    public string $feedback = '';

    public function mount(Empresa $empresa): void
    {
        $this->authorizeAdmin();
        $this->empresa = $empresa;
    }

    public function saveAnthropicApiKey(): void
    {
        $this->authorizeAdmin();
        $this->anthropicApiKey = trim($this->anthropicApiKey);
        $this->validate([
            'anthropicApiKey' => ['required', 'string', 'min:8', 'max:255', 'regex:' . AnthropicKeyResolver::KEY_PATTERN],
        ], [
            'anthropicApiKey.required' => 'Informe a chave da API Anthropic da empresa.',
            'anthropicApiKey.min' => 'A chave da API Anthropic parece muito curta.',
            'anthropicApiKey.regex' => __('messages.anthropic_key_invalid_format'),
        ]);

        $this->empresa->update([
            'anthropic_api_key' => trim($this->anthropicApiKey),
        ]);
        $this->empresa->refresh();
        $this->anthropicApiKey = '';

        app(AuditLogger::class)->record(
            action: 'superadmin.tenant_anthropic_key_updated',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'empresa',
            targetId: $this->empresa->id,
            context: ['has_custom_key' => true],
        );

        $this->feedback = "Chave da API Anthropic atualizada e criptografada para '{$this->empresa->nome}'.";
    }

    public function clearAnthropicApiKey(): void
    {
        $this->authorizeAdmin();

        $this->empresa->update(['anthropic_api_key' => null]);
        $this->empresa->refresh();
        $this->anthropicApiKey = '';

        app(AuditLogger::class)->record(
            action: 'superadmin.tenant_anthropic_key_updated',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'empresa',
            targetId: $this->empresa->id,
            context: ['has_custom_key' => false],
        );

        $this->feedback = "Chave própria removida. '{$this->empresa->nome}' agora usa a chave fallback da plataforma.";
    }

    public function generateIntegrationDraft(): void
    {
        $draft = $this->draftFromBriefing('integration');
        if ($draft === null) {
            return;
        }

        $this->intNome = $draft['name'];
        $this->intBaseUrl = $draft['base_url'];
        $this->intAuthType = $draft['auth_type'];
        $this->intAuthHeader = $draft['auth_header'];
        $this->intHealthPath = $draft['health_path'];
        $this->reset('intUsername', 'intSecretToken', 'editingIntegrationId');
        $this->aiIntegrationDraft = true;
        $this->feedback = 'Revise a integração abaixo. Complete a URL e a credencial nos campos próprios.';
    }

    public function generateToolDraft(): void
    {
        $draft = $this->draftFromBriefing('tool');
        if ($draft === null) {
            return;
        }

        $this->reset('responseMapping', 'toolMapping', 'sampleInput', 'samplePreview');
        $this->toolName = $draft['name'];
        $this->toolDescription = $draft['description'];
        $this->toolHandlerType = $draft['handler'];
        $this->toolHttpMethod = $draft['method'] ?: 'GET';
        $this->toolHttpPath = $draft['path'];
        $this->toolInternalAction = $draft['action'];
        $this->toolInputSchemaJson = $draft['schema_json'];
        $this->toolIntegrationId = null;
        $this->editingToolId = null;
        $this->aiToolDraft = true;
        $this->toolRisk = $this->reviewedToolRisk();
        $this->feedback = 'Revise a ferramenta. Se for HTTP, selecione a integração para autorizar o vínculo.';
    }

    private function reviewedToolRisk(): string
    {
        $writes = $this->toolHandlerType === Tool::HANDLER_HTTP
            ? $this->toolHttpMethod !== 'GET'
            : !in_array($this->toolInternalAction, ['search_contacts', 'get_lead_context', 'check_availability'], true);

        return $writes ? Tool::RISK_WRITE_CRITICAL : Tool::RISK_READ_ONLY;
    }

    public function createIntegration(): void
    {
        $this->authorizeAdmin();

        $credentials = null;
        if ($this->intAuthType === Integration::AUTH_BEARER && trim($this->intSecretToken) !== '') {
            $credentials = ['token' => trim($this->intSecretToken)];
        } elseif ($this->intAuthType === Integration::AUTH_API_KEY && trim($this->intSecretToken) !== '') {
            $credentials = ['api_key' => trim($this->intSecretToken)];
        } elseif ($this->intAuthType === Integration::AUTH_BASIC && ($this->intUsername !== '' || $this->intSecretToken !== '')) {
            $this->validate(['intUsername' => ['required', 'max:255', 'not_regex:/:/'], 'intSecretToken' => 'required']);
            $credentials = ['username' => trim($this->intUsername), 'password' => $this->intSecretToken];
        }

        $attributes = [
            'nome' => $this->intNome,
            'base_url' => $this->intBaseUrl,
            'auth_type' => $this->intAuthType,
            'auth_header' => $this->intAuthHeader ?: null,
            'credentials' => $credentials,
            'health_path' => $this->intHealthPath ?: null,
        ];

        if ($this->editingIntegrationId) {
            $integration = $this->empresa->integrations()->findOrFail($this->editingIntegrationId);
            try {
                $integration = app(IntegrationHub::class)->updateIntegration($integration, $attributes);
            } catch (InvalidArgumentException $e) {
                $this->addError('intBaseUrl', $e->getMessage());

                return;
            }
            app(AuditLogger::class)->record(
                action: 'integration.updated',
                actor: auth()->user(),
                empresa: $this->empresa,
                targetType: 'integration',
                targetId: $integration->id,
                context: ['nome' => $integration->nome, 'auth_type' => $integration->auth_type, 'credentials_changed' => $credentials !== null],
            );
            $this->cancelIntegrationEdit();
            $this->feedback = "Integração '{$integration->nome}' atualizada.";

            return;
        }

        try {
            $integration = app(IntegrationHub::class)->createIntegration($this->empresa, $attributes + ['ativo' => false]);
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

        $this->reset('intNome', 'intBaseUrl', 'intAuthHeader', 'intUsername', 'intSecretToken');
        $this->intAuthType = Integration::AUTH_NONE;
        $this->intHealthPath = '/health';
        $this->feedback = "Integração '{$integration->nome}' salva pausada. Teste a conexão antes de ativar.";
        $this->reset('aiIntegrationDraft');
    }

    public function editIntegration(int $integrationId): void
    {
        $this->authorizeAdmin();
        $integration = $this->empresa->integrations()->findOrFail($integrationId);
        $this->editingIntegrationId = $integration->id;
        $this->aiIntegrationDraft = false;
        $this->intNome = $integration->nome;
        $this->intBaseUrl = (string) $integration->base_url;
        $this->intAuthType = (string) $integration->auth_type;
        $this->intAuthHeader = (string) ($integration->auth_header ?? '');
        $this->intHealthPath = (string) ($integration->health_path ?? '');
        $this->reset('intUsername', 'intSecretToken');
        $this->resetErrorBag();
    }

    public function cancelIntegrationEdit(): void
    {
        $this->reset('editingIntegrationId', 'intNome', 'intBaseUrl', 'intAuthHeader', 'intUsername', 'intSecretToken', 'aiIntegrationDraft');
        $this->intAuthType = Integration::AUTH_NONE;
        $this->intHealthPath = '/health';
        $this->resetErrorBag();
    }

    /** The AI changes the integration open in the form. Credentials never go to the AI and stay as they are. */
    public function reviseIntegrationWithAi(): void
    {
        $this->authorizeAdmin();
        if (!$this->editingIntegrationId) {
            return;
        }
        $draft = $this->revisionFromBriefing('integration', [
            'name' => $this->intNome,
            'base_url' => $this->intBaseUrl,
            'auth_type' => $this->intAuthType,
            'auth_header' => $this->intAuthHeader,
            'health_path' => $this->intHealthPath,
        ]);
        if ($draft === null) {
            return;
        }

        $this->intNome = $draft['name'];
        $this->reset('intUsername', 'intSecretToken');
        $this->intBaseUrl = $draft['base_url'] ?: $this->intBaseUrl;
        $this->intAuthType = $draft['auth_type'];
        $this->intAuthHeader = $draft['auth_header'];
        $this->intHealthPath = $draft['health_path'];
        $this->feedback = 'A IA ajustou a integração no formulário. Revise e clique em Salvar alterações.';
    }

    public function deleteIntegration(int $integrationId): void
    {
        $this->authorizeAdmin();
        $this->resetErrorBag('acao');
        $integration = $this->empresa->integrations()->findOrFail($integrationId);
        $nome = $integration->nome;

        try {
            app(IntegrationHub::class)->deleteIntegration($integration);
        } catch (InvalidArgumentException $e) {
            $this->addError('acao', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'integration.deleted',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'integration',
            targetId: $integrationId,
            context: ['nome' => $nome],
        );
        if ($this->editingIntegrationId === $integrationId) {
            $this->cancelIntegrationEdit();
        }
        $this->feedback = "Integração '{$nome}' e suas ferramentas foram excluídas.";
    }

    public function editTool(int $toolId): void
    {
        $this->authorizeAdmin();
        $tool = $this->empresa->tools()->findOrFail($toolId);
        $operation = (array) $tool->operation;
        $this->editingToolId = $tool->id;
        $this->aiToolDraft = false;
        $this->reset('sampleInput', 'samplePreview');
        $this->responseMapping = json_encode((object) ($operation['response_mapping'] ?? []), JSON_THROW_ON_ERROR);
        $this->toolMapping = json_encode((object) ($operation['mapping'] ?? []), JSON_THROW_ON_ERROR);
        $this->toolName = $tool->name;
        $this->toolDescription = (string) $tool->description;
        $this->toolHandlerType = (string) $tool->handler_type;
        $this->toolIntegrationId = $tool->integration_id;
        $this->toolHttpMethod = (string) ($operation['method'] ?? 'GET');
        $this->toolHttpPath = (string) ($operation['path'] ?? '/');
        $this->toolInternalAction = (string) ($operation['action'] ?? 'search_contacts');
        $this->toolRisk = (string) $tool->risk;
        $this->toolPolitica = (string) ($tool->politica ?: Tool::POLITICA_AUTO);
        $this->toolInputSchemaJson = (string) json_encode($tool->input_schema ?? ['type' => 'object'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $this->resetErrorBag();
    }

    public function cancelToolEdit(): void
    {
        $this->reset('responseMapping', 'toolMapping', 'sampleInput', 'samplePreview', 'editingToolId', 'toolName', 'toolDescription', 'toolHandlerType', 'toolIntegrationId', 'toolHttpMethod',
            'toolHttpPath', 'toolInternalAction', 'toolRisk', 'toolPolitica', 'toolInputSchemaJson', 'aiToolDraft');
        $this->resetErrorBag();
    }

    /** The AI changes the tool open in the form; its name stays because agents call it by name. */
    public function reviseToolWithAi(): void
    {
        $this->authorizeAdmin();
        if (!$this->editingToolId) {
            return;
        }
        $draft = $this->revisionFromBriefing('tool', [
            'name' => $this->toolName,
            'description' => $this->toolDescription,
            'handler' => $this->toolHandlerType,
            'method' => $this->toolHandlerType === Tool::HANDLER_HTTP ? $this->toolHttpMethod : '',
            'path' => $this->toolHandlerType === Tool::HANDLER_HTTP ? $this->toolHttpPath : '',
            'action' => $this->toolHandlerType === Tool::HANDLER_INTERNAL ? $this->toolInternalAction : '',
            'schema_json' => $this->toolInputSchemaJson,
        ]);
        if ($draft === null) {
            return;
        }

        $this->toolDescription = $draft['description'];
        $this->toolHandlerType = $draft['handler'];
        $this->toolHttpMethod = $draft['method'] ?: 'GET';
        $this->toolHttpPath = $draft['path'] ?: $this->toolHttpPath;
        $this->toolInternalAction = $draft['action'] ?: $this->toolInternalAction;
        $this->toolInputSchemaJson = $draft['schema_json'];
        if ($this->reviewedToolRisk() === Tool::RISK_WRITE_CRITICAL) {
            $this->toolRisk = Tool::RISK_WRITE_CRITICAL;
        }
        $this->feedback = 'A IA ajustou a ferramenta no formulário. Revise e clique em Salvar alterações.';
    }

    public function deleteTool(int $toolId): void
    {
        $this->authorizeAdmin();
        $this->resetErrorBag('acao');
        $tool = $this->empresa->tools()->findOrFail($toolId);
        $name = $tool->name;

        try {
            app(IntegrationHub::class)->deleteTool($tool);
        } catch (InvalidArgumentException $e) {
            $this->addError('acao', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'tool.deleted',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'tool',
            targetId: $toolId,
            context: ['name' => $name],
        );
        if ($this->editingToolId === $toolId) {
            $this->cancelToolEdit();
        }
        $this->feedback = "Ferramenta '{$name}' excluída.";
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

    public function loadToolPreset(string $name): void
    {
        $this->authorizeAdmin();
        $this->reset('responseMapping', 'toolMapping', 'sampleInput', 'samplePreview');
        $preset = ToolPresets::definitions()[$name] ?? null;
        abort_unless($preset, 404);

        $this->aiToolDraft = false;
        $this->editingToolId = null;
        $this->toolName = $name;
        $this->toolDescription = $preset['description'];
        $this->toolHandlerType = $preset['type'];
        $this->toolIntegrationId = null;
        $this->toolHttpMethod = $preset['method'];
        $this->toolHttpPath = '';
        $this->toolInternalAction = $preset['operation'];
        $this->toolRisk = $preset['risk'];
        $this->toolInputSchemaJson = json_encode($preset['schema'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->resetErrorBag();
    }

    public function previewTool(int $id): void
    {
        $this->authorizeAdmin();
        $this->samplePreview = '';
        $this->resetValidation('sampleInput');
        $tool = $this->empresa->tools()->where('handler_type', Tool::HANDLER_HTTP)->findOrFail($id);
        $input = json_decode($this->sampleInput, true);
        if (!is_array($input) || !str_starts_with(trim($this->sampleInput), '{')) {
            $this->addError('sampleInput', 'Informe um objeto JSON de exemplo.');

            return;
        }
        try {
            $preview = app(ToolExecutor::class)->previewHttp($tool, $input);
            $this->samplePreview = $tool->name.' · '.json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException $e) {
            $this->addError('sampleInput', $e->getMessage());
        }
    }

    public function registerTool(): void
    {
        $this->authorizeAdmin();
        $schema = json_decode($this->toolInputSchemaJson, true);
        if (!is_array($schema)) {
            $this->addError('toolInputSchemaJson', 'JSON Schema inválido.');

            return;
        }

        $mapping = json_decode($this->toolMapping, true);
        if ($this->toolHandlerType === Tool::HANDLER_HTTP && (!is_array($mapping) || !str_starts_with(trim($this->toolMapping), '{'))) {
            $this->addError('toolMapping', 'Use um objeto JSON para mapear campos.');

            return;
        }
        $responseMapping = json_decode($this->responseMapping, true);
        if ($this->toolHandlerType === Tool::HANDLER_HTTP && (!is_array($responseMapping) || !str_starts_with(trim($this->responseMapping), '{'))) {
            $this->addError('responseMapping', 'Informe um objeto JSON com os campos de retorno.');

            return;
        }
        $operation = $this->toolHandlerType === Tool::HANDLER_HTTP
            ? ['method' => $this->toolHttpMethod, 'path' => $this->toolHttpPath, 'mapping' => $mapping, 'response_mapping' => $responseMapping]
            : ['action' => $this->toolInternalAction];

        if ($this->editingToolId) {
            $tool = $this->empresa->tools()->findOrFail($this->editingToolId);
            try {
                $tool = app(IntegrationHub::class)->updateTool($tool, [
                    'description' => $this->toolDescription,
                    'handler_type' => $this->toolHandlerType,
                    'integration_id' => $this->toolHandlerType === Tool::HANDLER_HTTP ? $this->toolIntegrationId : null,
                    'operation' => $operation,
                    'input_schema' => $schema,
                    'risk' => $this->toolRisk,
                    'politica' => $this->toolPolitica,
                    'timeout_seconds' => $tool->timeout_seconds,
                ]);
            } catch (InvalidArgumentException $e) {
                $this->addError('toolName', $e->getMessage());

                return;
            }
            app(AuditLogger::class)->record(
                action: 'tool.updated',
                actor: auth()->user(),
                empresa: $this->empresa,
                targetType: 'tool',
                targetId: $tool->id,
                context: ['name' => $tool->name, 'risk' => $tool->risk],
            );
            $this->cancelToolEdit();
            $this->feedback = "Ferramenta '{$tool->name}' atualizada.";

            return;
        }

        try {
            $tool = app(IntegrationHub::class)->registerTool($this->empresa, [
                'name' => $this->toolName,
                'description' => $this->toolDescription,
                'handler_type' => $this->toolHandlerType,
                'integration_id' => $this->toolHandlerType === Tool::HANDLER_HTTP ? $this->toolIntegrationId : null,
                'operation' => $operation,
                'input_schema' => $schema,
                'risk' => $this->aiToolDraft && $this->reviewedToolRisk() === Tool::RISK_WRITE_CRITICAL
                    ? Tool::RISK_WRITE_CRITICAL : $this->toolRisk,
                'politica' => $this->toolPolitica,
                'ativo' => !$this->aiToolDraft,
            ]);
        } catch (InvalidArgumentException $e) {
            $this->addError('toolName', $e->getMessage());

            return;
        }

        $this->reset('toolName', 'toolDescription');
        $this->feedback = $this->aiToolDraft
            ? "Ferramenta '{$tool->name}' salva pausada."
            : "Ferramenta '{$tool->name}' registrada.";
        $this->reset('aiToolDraft');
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
        if (!$integration->ativo && (!$integration->last_test_ok
            || ($integration->auth_type !== Integration::AUTH_NONE && !$integration->authHeaders()))) {
            $this->feedback = 'Configure as credenciais e teste a conexão antes de ativar.';

            return;
        }
        $this->empresa->integrations()->whereKey($integrationId)
            ->when(!$integration->ativo, fn ($query) => $query->where('last_test_ok', true))
            ->update(['ativo' => !$integration->ativo]);
        $integration->refresh();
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
        abort_unless(app(RoleAccessService::class)->isSuperAdmin(auth()->user()), 403);
    }

    public function render()
    {
        $this->authorizeAdmin();

        return view('livewire.platform.integrations-manager', [
            'canAdmin' => true,
            'hasCustomAnthropicKey' => $this->empresa->hasCustomAnthropicApiKey(),
            'maskedAnthropicKey' => $this->empresa->maskedAnthropicApiKey(),
            'hasFallbackAnthropicKey' => app(AnthropicKeyResolver::class)->fallbackKey() !== null,
            'integrations' => $this->empresa->integrations()->orderBy('id')->get(),
            'toolPresets' => ToolPresets::definitions(),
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
