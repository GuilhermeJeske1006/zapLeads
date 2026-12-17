<?php

namespace App\Services\Tools;

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\Tool;
use App\Support\Net\SafeHttp;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manages tenant-owned external integrations (admin-approved base URLs, encrypted credentials,
 * connection tests) and typed tool registrations bound to agents.
 */
class IntegrationHub
{
    private const CONNECTION_FIELDS = ['base_url', 'auth_type', 'auth_header', 'credentials_encrypted', 'health_path'];

    private function connectionState(Integration $integration): array
    {
        return array_map(fn ($key) => $integration->getAttributes()[$key] ?? null, self::CONNECTION_FIELDS);
    }

    public const ALLOWED_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public const INTERNAL_ACTIONS = [
        'search_contacts',
        'create_lead',
        'handoff',
        'get_lead_context',
        'update_custom_field',
        'check_availability',
        'book_meeting',
    ];

    public function __construct(private readonly SafeHttp $http) {}

    /** @param array<string, mixed> $attributes */
    public function createIntegration(Empresa $empresa, array $attributes): Integration
    {
        $clean = $this->integrationAttributes($empresa, $attributes);
        $credentials = is_array($attributes['credentials'] ?? null) ? $attributes['credentials'] : null;

        return Integration::create($clean + [
            'empresa_id' => $empresa->id,
            'tipo' => 'http',
            'credentials_encrypted' => $clean['auth_type'] === Integration::AUTH_NONE ? null : $credentials,
            'ativo' => (bool) ($attributes['ativo'] ?? true),
        ]);
    }

    /**
     * Changes an integration. Without new credentials the stored ones stay, but only while the
     * host and the kind of authentication stay too: a token is never sent to a host it wasn't typed for.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateIntegration(Integration $integration, array $attributes): Integration
    {
        $clean = $this->integrationAttributes($integration->empresa, $attributes, $integration->id);
        $credentials = is_array($attributes['credentials'] ?? null) ? $attributes['credentials'] : null;

        if ($clean['auth_type'] === Integration::AUTH_NONE) {
            $clean['credentials_encrypted'] = null;
        } elseif ($credentials !== null) {
            $clean['credentials_encrypted'] = $credentials;
        } elseif ($clean['auth_type'] !== $integration->auth_type
            || parse_url($clean['base_url'], PHP_URL_HOST) !== parse_url((string) $integration->base_url, PHP_URL_HOST)) {
            throw new InvalidArgumentException('Informe o token ou a chave novamente: a autenticação ou o domínio mudaram.');
        }

        DB::transaction(function () use ($integration, $clean) {
            $current = Integration::lockForUpdate()->findOrFail($integration->id);
            if ($this->connectionState($current) !== $this->connectionState($integration)) {
                throw new InvalidArgumentException('A conexão mudou. Reabra a integração antes de salvar.');
            }
            $current->fill($clean);
            if ($current->isDirty(self::CONNECTION_FIELDS)) {
                $current->fill(['last_test_ok' => null, 'last_tested_at' => null, 'last_error' => null, 'ativo' => false]);
            }
            $current->save();
        });

        return $integration->refresh();
    }

    /** Deletes a paused integration and its tools (and their agent bindings). */
    public function deleteIntegration(Integration $integration): void
    {
        if ($integration->ativo) {
            throw new InvalidArgumentException("Pause a integração '{$integration->nome}' antes de excluí-la.");
        }
        $toolIds = Tool::where('empresa_id', $integration->empresa_id)->where('integration_id', $integration->id)->pluck('id');
        $this->assertNoPendingApprovals($integration->empresa_id, $toolIds->all());

        $integration->delete();
    }

    /** Deletes a paused tool and its agent bindings. Agent drafts drop it the next time they are saved. */
    public function deleteTool(Tool $tool): void
    {
        if ($tool->ativo) {
            throw new InvalidArgumentException("Pause a ferramenta '{$tool->name}' antes de excluí-la.");
        }
        $this->assertNoPendingApprovals($tool->empresa_id, [$tool->id]);

        $tool->delete();
    }

    /** @param list<int> $toolIds */
    private function assertNoPendingApprovals(int $empresaId, array $toolIds): void
    {
        if ($toolIds !== [] && ApprovalRequest::where('empresa_id', $empresaId)->whereIn('tool_id', $toolIds)
            ->where('status', ApprovalRequest::STATUS_PENDING)->exists()) {
            throw new InvalidArgumentException('Há solicitações de aprovação pendentes para esta ferramenta. Aprove ou rejeite antes de excluir.');
        }
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array{nome: string, base_url: string, auth_type: string, auth_header: ?string, health_path: ?string}
     */
    private function integrationAttributes(Empresa $empresa, array $attributes, ?int $ignoreId = null): array
    {
        $nome = trim((string) ($attributes['nome'] ?? ''));
        if ($nome === '' || mb_strlen($nome) > 80) {
            throw new InvalidArgumentException('nome da integração é obrigatório (até 80 caracteres).');
        }
        if (Integration::where('empresa_id', $empresa->id)->where('nome', $nome)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists()) {
            throw new InvalidArgumentException("Já existe uma integração chamada '{$nome}'.");
        }

        $baseUrl = $this->validateBaseUrl((string) ($attributes['base_url'] ?? ''));
        $authType = (string) ($attributes['auth_type'] ?? Integration::AUTH_NONE);
        if (!in_array($authType, Integration::AUTH_TYPES, true)) {
            throw new InvalidArgumentException("auth_type inválido: {$authType}");
        }

        $healthPath = isset($attributes['health_path']) && trim((string) $attributes['health_path']) !== ''
            ? $this->validateRelativePath((string) $attributes['health_path'])
            : null;

        $authHeader = isset($attributes['auth_header']) && trim((string) $attributes['auth_header']) !== ''
            ? trim((string) $attributes['auth_header'])
            : null;
        if ($authHeader !== null && !preg_match('/^[A-Za-z0-9-]+$/', $authHeader)) {
            throw new InvalidArgumentException('auth_header inválido.');
        }

        return [
            'nome' => $nome,
            'base_url' => $baseUrl,
            'auth_type' => $authType,
            'auth_header' => $authHeader,
            'health_path' => $healthPath,
        ];
    }

    /** @return array{ok: bool, status: ?int, error: ?string} */
    public function testConnection(Integration $integration): array
    {
        if ($integration->auth_type !== Integration::AUTH_NONE && !$integration->authHeaders()) {
            return ['ok' => false, 'status' => 0, 'error' => 'Informe as credenciais antes de testar.'];
        }
        $state = $this->connectionState($integration);
        $url = rtrim($integration->base_url, '/') . ($integration->health_path ?: '/');
        $result = $this->http->request(
            method: 'GET',
            url: $url,
            headers: $integration->authHeaders(),
            timeout: 10,
            requireHttps: true,
        );

        $error = $result['error'] ? (string) LogRedactor::redact($result['error']) : null;
        $saved = DB::transaction(function () use ($integration, $state, $result, $error) {
            $current = Integration::lockForUpdate()->find($integration->id);
            if (!$current || $this->connectionState($current) !== $state) {
                return false;
            }

            return $current->update([
                'last_tested_at' => now(),
                'last_test_ok' => $result['ok'],
                'last_error' => $error ? mb_substr($error, 0, 300) : null,
            ]);
        });
        if (!$saved) {
            return ['ok' => false, 'status' => 0, 'error' => 'Configuração alterada. Teste novamente.'];
        }
        $integration->refresh();

        return ['ok' => $result['ok'], 'status' => $result['status'], 'error' => $error];
    }

    /** @param array<string, mixed> $spec */
    public function registerTool(Empresa $empresa, array $spec): Tool
    {
        $name = trim((string) ($spec['name'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $name)) {
            throw new InvalidArgumentException('name da ferramenta deve usar snake_case (2..64 caracteres).');
        }
        if (Tool::where('empresa_id', $empresa->id)->where('name', $name)->exists()) {
            throw new InvalidArgumentException("Já existe uma ferramenta chamada '{$name}'.");
        }

        return Tool::create($this->toolAttributes($empresa, $spec) + [
            'empresa_id' => $empresa->id,
            'name' => $name,
            'ativo' => (bool) ($spec['ativo'] ?? true),
        ]);
    }

    /**
     * Changes a tool. Its name stays: agents and workflows call it by name.
     *
     * @param array<string, mixed> $spec
     */
    public function updateTool(Tool $tool, array $spec): Tool
    {
        $this->assertNoPendingApprovals($tool->empresa_id, [$tool->id]);
        $tool->update($this->toolAttributes($tool->empresa, $spec + ['politica' => $tool->politica]));

        return $tool->refresh();
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function toolAttributes(Empresa $empresa, array $spec): array
    {
        $description = trim((string) ($spec['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 300) {
            throw new InvalidArgumentException('description é obrigatória (até 300 caracteres).');
        }

        $handlerType = (string) ($spec['handler_type'] ?? Tool::HANDLER_HTTP);
        if (!in_array($handlerType, [Tool::HANDLER_HTTP, Tool::HANDLER_INTERNAL], true)) {
            throw new InvalidArgumentException("handler_type inválido: {$handlerType}");
        }

        $risk = (string) ($spec['risk'] ?? Tool::RISK_READ_ONLY);
        if (!in_array($risk, Tool::RISKS, true)) {
            throw new InvalidArgumentException("risk inválido: {$risk}");
        }

        $schema = $spec['input_schema'] ?? null;
        if (!is_array($schema) || ($schema['type'] ?? null) !== 'object') {
            throw new InvalidArgumentException('input_schema deve ser um JSON Schema com type=object.');
        }
        $schema['additionalProperties'] = false;
        // The tenant (empresa, filial, cliente) comes from the server, never from the model.
        foreach (array_keys(is_array($schema['properties'] ?? null) ? $schema['properties'] : []) as $property) {
            if (preg_match('/^(empresa|company|tenant|filial|branch|account|conta)_?(id|uuid)$/i', (string) $property)) {
                throw new InvalidArgumentException("O campo {$property} identifica a empresa e não pode vir do agente.");
            }
        }

        $politica = (string) ($spec['politica'] ?? Tool::POLITICA_AUTO);
        if (!in_array($politica, Tool::POLITICAS, true)) {
            throw new InvalidArgumentException("politica inválida: {$politica}");
        }

        $operation = is_array($spec['operation'] ?? null) ? $spec['operation'] : [];
        $integrationId = null;

        if ($handlerType === Tool::HANDLER_HTTP) {
            $integration = Integration::where('empresa_id', $empresa->id)->find($spec['integration_id'] ?? null);
            if (!$integration) {
                throw new InvalidArgumentException('Integração não encontrada para esta empresa.');
            }
            $integrationId = $integration->id;

            $method = strtoupper(trim((string) ($operation['method'] ?? 'GET')));
            if (!in_array($method, self::ALLOWED_METHODS, true)) {
                throw new InvalidArgumentException("Método HTTP não permitido: {$method}");
            }
            $path = $this->validateRelativePath((string) ($operation['path'] ?? ''));
            $mapping = $operation['mapping'] ?? [];
            if (!is_array($mapping)) {
                throw new InvalidArgumentException('Mapeamento inválido.');
            }
            $destinations = [];
            foreach ($mapping as $from => $to) {
                if (!isset($schema['properties'][$from]) || !is_string($to)
                    || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]{0,79}$/D', $to)
                    || isset($destinations[$to]) || ($from !== $to && isset($schema['properties'][$to]))) {
                    throw new InvalidArgumentException('Confira os nomes e destinos do mapeamento. Cada campo precisa de um destino exclusivo.');
                }
                $destinations[$to] = true;
            }
            $responseMapping = $operation['response_mapping'] ?? [];
            $operation = ['method' => $method, 'path' => $path];
            if (!is_array($responseMapping) || count($responseMapping) > 50) {
                throw new InvalidArgumentException('Informe até 50 campos de retorno.');
            }
            foreach ($responseMapping as $alias => $source) {
                if (!is_string($alias) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]{0,79}$/D', $alias)
                    || !is_string($source) || !preg_match('/^[a-zA-Z0-9_-]{1,80}(?:\.[a-zA-Z0-9_-]{1,80}){0,9}$/D', $source)) {
                    throw new InvalidArgumentException('Confira o nome do campo e o caminho na resposta da API.');
                }
            }
            if ($responseMapping) {
                $operation['response_mapping'] = $responseMapping;
            }
            if ($mapping) {
                $operation['mapping'] = $mapping;
            }
        } else {
            $action = (string) ($operation['action'] ?? '');
            if (!in_array($action, self::INTERNAL_ACTIONS, true)) {
                throw new InvalidArgumentException("Ação interna desconhecida: {$action}");
            }
            $operation = ['action' => $action];
        }

        $timeout = max(1, min(30, (int) ($spec['timeout_seconds'] ?? 15)));
        $requiresApproval = (bool) ($spec['requires_approval'] ?? false) || $risk === Tool::RISK_WRITE_CRITICAL;

        return [
            'integration_id' => $integrationId,
            'description' => $description,
            'handler_type' => $handlerType,
            'operation' => $operation,
            'input_schema' => $schema,
            'risk' => $risk,
            'requires_approval' => $requiresApproval,
            'politica' => $politica,
            'timeout_seconds' => $timeout,
        ];
    }

    public function attachToAgent(Agent $agent, Tool $tool): void
    {
        if ((int) $agent->empresa_id !== (int) $tool->empresa_id) {
            throw new InvalidArgumentException('Ferramenta não pertence à mesma empresa do agente.');
        }

        DB::table('agent_tools')->updateOrInsert(
            ['agent_id' => $agent->id, 'tool_id' => $tool->id],
            ['empresa_id' => $agent->empresa_id, 'ativo' => true, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    public function detachFromAgent(Agent $agent, Tool $tool): void
    {
        DB::table('agent_tools')
            ->where('agent_id', $agent->id)
            ->where('tool_id', $tool->id)
            ->where('empresa_id', $agent->empresa_id)
            ->delete();
    }

    private function validateBaseUrl(string $raw): string
    {
        $url = rtrim(trim($raw), '/');
        $parts = parse_url($url);

        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'], $parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('base_url deve ser uma URL https:// limpa, sem credenciais, query ou fragmento.');
        }

        if (!$this->http->allows($url)) {
            throw new InvalidArgumentException('base_url bloqueada pela política de egress seguro (SSRF / destino interno).');
        }

        return $url;
    }

    private function validateRelativePath(string $raw): string
    {
        $path = trim($raw);
        if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new InvalidArgumentException('path deve ser um caminho relativo iniciado por "/".');
        }
        if (str_contains($path, '..') || str_contains($path, '://') || preg_match('/[\s?#\\\\]/', $path)) {
            throw new InvalidArgumentException('path contém caracteres ou traversal não permitidos.');
        }

        return $path;
    }
}
