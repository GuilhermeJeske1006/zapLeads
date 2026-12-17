<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentDelegation;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\UsageRecord;
use App\Services\AIService;
use App\Services\Costs\UsageMeter;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\UsageLedgerService;
use App\Services\Templates\CustomFieldService;
use App\Services\Tools\LogRedactor;
use App\Services\Tools\ToolExecutor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Structured supervisor -> specialist delegation inside the same tenant.
 *
 * Guarantees:
 * - Same-tenant and explicit authorization only.
 * - Cycle prevention (A -> A and A -> B -> A) and hard depth/step/timeout/quota limits.
 * - Zero privilege escalation: delegate effective tools are the intersection of supervisor and
 *   delegate authorized tools (delegate can never use tools the supervisor lacks).
 * - Only the responsible root agent responds to the channel; delegates return structured JSON only.
 */
class AgentDelegationService
{
    private const DELEGATE_RESPONSE_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'resumo' => ['type' => 'string', 'description' => 'Resumo objetivo da conclusão técnica para o agente supervisor.'],
            'dados_json' => ['type' => 'string', 'description' => 'Objeto JSON serializado com dados estruturados da resposta.'],
            'precisa_humano' => ['type' => 'boolean'],
            'confianca' => ['type' => 'string', 'enum' => ['alta', 'media', 'baixa']],
        ],
        'required' => ['resumo', 'dados_json', 'precisa_humano', 'confianca'],
        'additionalProperties' => false,
    ];

    private const DELEGATE_WITH_TOOLS_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'resumo' => ['type' => 'string'],
            'dados_json' => ['type' => 'string'],
            'precisa_humano' => ['type' => 'boolean'],
            'confianca' => ['type' => 'string', 'enum' => ['alta', 'media', 'baixa']],
            'tool_call' => [
                'anyOf' => [
                    [
                        'type' => 'object',
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'input_json' => ['type' => 'string'],
                        ],
                        'required' => ['name', 'input_json'],
                        'additionalProperties' => false,
                    ],
                    ['type' => 'null'],
                ],
            ],
            'delegate_call' => [
                'anyOf' => [
                    [
                        'type' => 'object',
                        'properties' => [
                            'agent_id' => ['type' => 'integer'],
                            'objetivo' => ['type' => 'string'],
                            'contexto' => ['type' => 'string'],
                        ],
                        'required' => ['agent_id', 'objetivo', 'contexto'],
                        'additionalProperties' => false,
                    ],
                    ['type' => 'null'],
                ],
            ],
        ],
        'required' => ['resumo', 'dados_json', 'precisa_humano', 'confianca', 'tool_call', 'delegate_call'],
        'additionalProperties' => false,
    ];

    public function __construct(
        private readonly AIService $ai,
        private readonly KillSwitchService $killSwitch,
        private readonly UsageLedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param array{objetivo: string, contexto?: string, parametros?: array<string, mixed>} $task
     * @param list<int> $visitedAgentIds
     * @param list<string> $supervisorAuthorizedTools
     */
    public function delegate(
        Empresa $empresa,
        Agent $supervisor,
        AgentRun $parentRun,
        int $delegateAgentId,
        array $task,
        ?Conversation $conversation = null,
        array $visitedAgentIds = [],
        int $currentDepth = 0,
        ?int $maxDepth = null,
        array $supervisorAuthorizedTools = [],
        ?int $deadlineNs = null,
    ): AgentDelegation {
        $started = hrtime(true);
        $elapsed = fn () => (int) ((hrtime(true) - $started) / 1_000_000);
        $rootCorrelationId = $parentRun->root_correlation_id ?: $parentRun->correlation_id;
        $nextDepth = $currentDepth + 1;
        $visited = $visitedAgentIds !== [] ? $visitedAgentIds : [(int) $supervisor->id];

        $normalizedTask = [
            'objetivo' => mb_substr(trim((string) ($task['objetivo'] ?? '')), 0, 400),
            'contexto' => mb_substr(trim((string) ($task['contexto'] ?? '')), 0, 1200),
            'parametros' => is_array($task['parametros'] ?? null) ? $task['parametros'] : [],
        ];
        $redactedTask = LogRedactor::redactPii($normalizedTask);

        // 1. Kill switch check.
        if ($this->killSwitch->isHalted($empresa, KillSwitchService::SCOPE_DELEGATIONS)
            || $this->killSwitch->isHalted($empresa, KillSwitchService::SCOPE_AGENT_ENGINE)) {
            return $this->recordBlocked($empresa, $parentRun, $supervisor, $delegateAgentId, $rootCorrelationId, $nextDepth, $redactedTask, AgentDelegation::STATUS_BLOCKED_BUDGET, 'kill_switch_active', $elapsed());
        }

        // 2. Quota / budget check.
        $quotaCheck = $this->ledger->checkQuota($empresa, UsageRecord::METRIC_DELEGATION);
        if (!$quotaCheck['allowed']) {
            return $this->recordBlocked($empresa, $parentRun, $supervisor, $delegateAgentId, $rootCorrelationId, $nextDepth, $redactedTask, AgentDelegation::STATUS_BLOCKED_BUDGET, (string) $quotaCheck['reason'], $elapsed());
        }

        // 3. Timeout check.
        if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
            return $this->recordBlocked($empresa, $parentRun, $supervisor, $delegateAgentId, $rootCorrelationId, $nextDepth, $redactedTask, AgentDelegation::STATUS_BLOCKED_TIMEOUT, 'timeout_exceeded', $elapsed());
        }

        // 4. Cycle check (A -> A or A -> B -> A).
        if (in_array($delegateAgentId, $visited, true)) {
            return $this->recordBlocked($empresa, $parentRun, $supervisor, $delegateAgentId, $rootCorrelationId, $nextDepth, $redactedTask, AgentDelegation::STATUS_BLOCKED_CYCLE, 'delegation_cycle_detected', $elapsed());
        }

        // 5. Depth ceiling check.
        $platformMaxDepth = max(0, (int) config('agents.max_delegation_depth', 2));
        $supervisorVersion = $supervisor->publishedVersion();
        $supervisorConfig = $supervisorVersion?->config ?? [];
        $supervisorMaxDepth = (int) ($supervisorConfig['limites']['max_delegation_depth'] ?? 1);
        $effectiveMaxDepth = min($platformMaxDepth, $maxDepth ?? $supervisorMaxDepth);

        if ($nextDepth > $effectiveMaxDepth) {
            return $this->recordBlocked($empresa, $parentRun, $supervisor, $delegateAgentId, $rootCorrelationId, $nextDepth, $redactedTask, AgentDelegation::STATUS_BLOCKED_DEPTH, "max_depth_exceeded:{$effectiveMaxDepth}", $elapsed());
        }

        // 6. Explicit supervisor authorization check.
        $allowedDelegates = is_array($supervisorConfig['delegados_permitidos'] ?? null)
            ? array_map('intval', $supervisorConfig['delegados_permitidos'])
            : [];
        if (!in_array($delegateAgentId, $allowedDelegates, true)) {
            return $this->recordBlocked($empresa, $parentRun, $supervisor, $delegateAgentId, $rootCorrelationId, $nextDepth, $redactedTask, AgentDelegation::STATUS_BLOCKED_UNAUTHORIZED, 'delegate_not_authorized_on_supervisor', $elapsed());
        }

        // 7. Same-tenant active delegate with published version.
        $delegate = Agent::whereKey($delegateAgentId)
            ->where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->first();
        $delegateVersion = $delegate?->publishedVersion();
        if (!$delegate || !$delegateVersion) {
            return $this->recordBlocked($empresa, $parentRun, $supervisor, $delegateAgentId, $rootCorrelationId, $nextDepth, $redactedTask, AgentDelegation::STATUS_BLOCKED_UNAUTHORIZED, 'delegate_unavailable_in_tenant', $elapsed());
        }

        // 8. Enforce zero privilege escalation: effective tools = supervisor tools ∩ delegate tools.
        $delegateOwnTools = $this->authorizedToolsFor($delegate, $delegateVersion->config);
        $effectiveTools = $delegateOwnTools->filter(
            fn (Tool $tool) => in_array($tool->name, $supervisorAuthorizedTools, true)
        )->values();
        $effectiveToolNames = $effectiveTools->pluck('name')->values()->all();

        $allowedBaseIds = KnowledgeBase::where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $delegateAgentIds = Agent::where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->whereKeyNot($delegate->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $delegateConfig = AgentConfig::normalize(
            $delegateVersion->config,
            $delegateOwnTools->pluck('name')->values()->all(),
            $allowedBaseIds,
            $delegateAgentIds,
        );

        $childRun = AgentRun::create([
            'empresa_id' => $empresa->id,
            'agent_id' => $delegate->id,
            'agent_version_id' => $delegateVersion->id,
            'parent_run_id' => $parentRun->id,
            'depth' => $nextDepth,
            'conversation_id' => $conversation?->id,
            'correlation_id' => (string) Str::uuid(),
            'root_correlation_id' => $rootCorrelationId,
            'status' => 'running',
            'modelo' => $delegateConfig['tier'],
        ]);

        $delegateDeadlineNs = $deadlineNs ?? ($started + (int) config('agents.delegation_timeout_seconds', 30) * 1_000_000_000);

        $delegateCostUsd = 0.0;
        try {
            $tracked = app(UsageMeter::class)->trackCost(fn () => $this->runDelegate(
                empresa: $empresa,
                delegate: $delegate,
                childRun: $childRun,
                delegateConfig: $delegateConfig,
                task: $normalizedTask,
                effectiveTools: $effectiveTools->all(),
                effectiveToolNames: $effectiveToolNames,
                conversation: $conversation,
                visited: [...$visited, (int) $delegate->id],
                depth: $nextDepth,
                maxDepth: $effectiveMaxDepth,
                deadlineNs: $delegateDeadlineNs,
            ));
            $result = $tracked['result'];
            $delegateCostUsd = $tracked['anthropic_usd'];
        } catch (\Throwable $e) {
            $childRun->update([
                'status' => 'failed',
                'erro' => mb_substr($e->getMessage(), 0, 300),
                'latencia_ms' => $elapsed(),
                'custo_usd' => $delegateCostUsd,
            ]);

            return $this->recordFinal(
                empresa: $empresa,
                parentRun: $parentRun,
                childRun: $childRun,
                supervisor: $supervisor,
                delegateAgentId: $delegate->id,
                correlationId: $rootCorrelationId,
                depth: $nextDepth,
                taskPayload: $redactedTask,
                resultPayload: null,
                status: AgentDelegation::STATUS_FAILED,
                erro: mb_substr($e->getMessage(), 0, 300),
                latencyMs: $elapsed(),
            );
        }

        $childRun->update([
            'status' => 'succeeded',
            'handoff' => false, // Only the responsible root agent triggers handoff/channel replies.
            'latencia_ms' => $elapsed(),
            'custo_usd' => $delegateCostUsd,
        ]);

        return $this->recordFinal(
            empresa: $empresa,
            parentRun: $parentRun,
            childRun: $childRun,
            supervisor: $supervisor,
            delegateAgentId: $delegate->id,
            correlationId: $rootCorrelationId,
            depth: $nextDepth,
            taskPayload: $redactedTask,
            resultPayload: LogRedactor::redactPii($result),
            status: AgentDelegation::STATUS_SUCCEEDED,
            erro: null,
            latencyMs: $elapsed(),
        );
    }

    /**
     * @param array{objetivo: string, contexto: string, parametros: array<string, mixed>} $task
     * @param list<Tool> $effectiveTools
     * @param list<string> $effectiveToolNames
     * @param list<int> $visited
     * @return array{resumo: string, dados: array<string, mixed>, precisa_humano: bool, confianca: string}
     */
    private function runDelegate(
        Empresa $empresa,
        Agent $delegate,
        AgentRun $childRun,
        array $delegateConfig,
        array $task,
        array $effectiveTools,
        array $effectiveToolNames,
        ?Conversation $conversation,
        array $visited,
        int $depth,
        int $maxDepth,
        int $deadlineNs,
    ): array {
        $knowledgeContext = '';
        if ($delegateConfig['base_conhecimento_ids'] !== [] && $task['objetivo'] !== '') {
            $knowledge = app(KnowledgeService::class);
            $hits = $knowledge->search($empresa, $task['objetivo'] . ' ' . $task['contexto'], $delegateConfig['base_conhecimento_ids'], limit: 3);
            $knowledgeContext = $knowledge->formatUntrustedContext($hits);
        }

        $canUseTools = $effectiveTools !== [] && $delegateConfig['limites']['max_tool_calls'] > 0;
        $canSubDelegate = $depth < $maxDepth && $delegateConfig['delegados_permitidos'] !== [] && $delegateConfig['limites']['max_delegations'] > 0;
        $interactive = $canUseTools || $canSubDelegate;
        $schema = $interactive ? self::DELEGATE_WITH_TOOLS_SCHEMA : self::DELEGATE_RESPONSE_SCHEMA;

        $systemParts = [
            "PAPEL: Você é o agente especialista '{$delegate->nome}' acionado internamente por um agente supervisor.",
            'REGRAS DE DELEGAÇÃO: Você NÃO responde diretamente ao cliente no canal. Retorne apenas conclusão estruturada para o supervisor.',
            "INSTRUÇÕES DO ESPECIALISTA:\n{$delegateConfig['instrucoes']}",
        ];
        if ($conversation && $conversation->exists) {
            $cf = app(CustomFieldService::class);
            $convFields = $cf->allFor($empresa, 'conversation', (int) $conversation->id);
            $lead = $conversation->lead;
            $leadFields = $lead ? $cf->allFor($empresa, 'lead', (int) $lead->id) : [];
            $contactCtx = array_filter([
                'lead_nome' => $lead?->nome,
                'lead_status' => $lead?->status,
                'lead_campos' => $leadFields !== [] ? $leadFields : null,
                'conversa_campos' => $convFields !== [] ? $convFields : null,
            ], fn ($v) => $v !== null && $v !== '');
            if ($contactCtx !== []) {
                $systemParts[] = 'CONTEXTO_DO_CONTATO (dados cadastrados e campos personalizados): '
                    . json_encode($contactCtx, JSON_UNESCAPED_UNICODE);
            }
        }
        if ($knowledgeContext !== '') {
            $systemParts[] = $knowledgeContext;
        }
        if ($canUseTools) {
            $catalog = array_map(fn (Tool $t) => [
                'name' => $t->name,
                'description' => $t->description,
                'risk' => $t->risk,
                'input_schema' => $t->input_schema,
            ], $effectiveTools);
            $systemParts[] = 'FERRAMENTAS EFETIVAS AUTORIZADAS (sem escalada de privilégios): ' . json_encode($catalog, JSON_UNESCAPED_UNICODE);
        }
        if ($canSubDelegate) {
            $subAgents = Agent::where('empresa_id', $empresa->id)
                ->where('ativo', true)
                ->whereIn('id', $delegateConfig['delegados_permitidos'])
                ->get(['id', 'nome', 'tipo']);
            $systemParts[] = 'ESPECIALISTAS SUB-DELEGÁVEIS: ' . json_encode($subAgents->toArray(), JSON_UNESCAPED_UNICODE);
        }

        $system = implode("\n\n", $systemParts);
        $basePrompt = 'TAREFA ESTRUTURADA DO SUPERVISOR: ' . json_encode($task, JSON_UNESCAPED_UNICODE);
        $tier = $delegateConfig['tier'];
        $effort = $tier === 'quality' ? 'low' : null;

        $maxSteps = $interactive ? max(2, min(4, $delegateConfig['limites']['max_steps'])) : 1;
        $maxToolCalls = $canUseTools ? min(3, $delegateConfig['limites']['max_tool_calls']) : 0;
        $toolCalls = 0;
        $extra = '';
        $reply = null;

        for ($step = 0; $step < $maxSteps; $step++) {
            if (hrtime(true) >= $deadlineNs) {
                throw new \RuntimeException('delegation_timeout_exceeded');
            }

            $reply = app(UsageMeter::class)->within(
                ['empresa_id' => $empresa->id, 'lead_id' => $conversation?->lead_id, 'origem' => 'delegacao'],
                fn () => $this->ai->structured($tier, $system, $basePrompt . $extra, $schema, 1500, $effort),
            );

            if (!is_array($reply) || !is_string($reply['resumo'] ?? null)) {
                throw new \RuntimeException('invalid_delegate_response');
            }

            $requestedTool = $interactive && is_array($reply['tool_call'] ?? null) ? $reply['tool_call'] : null;
            if ($requestedTool !== null) {
                $toolName = (string) ($requestedTool['name'] ?? '');
                // Hard check: prevent privilege escalation even if model hallucinates a tool the supervisor lacks.
                if (!in_array($toolName, $effectiveToolNames, true)) {
                    $extra .= "\n\nFerramenta '{$toolName}' bloqueada (privilege_escalation_blocked). Conclua sem usar esta ferramenta.";

                    continue;
                }
                if ($toolCalls >= $maxToolCalls) {
                    $extra .= "\n\nLimite de ferramentas atingido. Conclua agora.";

                    continue;
                }
                $toolCalls++;
                $parsedInput = json_decode((string) ($requestedTool['input_json'] ?? '{}'), true);
                $toolRun = app(ToolExecutor::class)->execute(
                    empresa: $empresa,
                    agent: $delegate,
                    toolName: $toolName,
                    input: is_array($parsedInput) ? $parsedInput : [],
                    conversation: $conversation,
                    agentRun: $childRun,
                    idempotencyKey: "{$childRun->correlation_id}:{$toolCalls}:{$toolName}",
                );

                $extra .= "\n\nResultado da ferramenta ({$toolName}): " . json_encode([
                    'status' => $toolRun->status,
                    'output' => $toolRun->output_redacted,
                    'error' => $toolRun->erro,
                ], JSON_UNESCAPED_UNICODE);

                continue;
            }

            $requestedDelegate = $interactive && is_array($reply['delegate_call'] ?? null) ? $reply['delegate_call'] : null;
            if ($requestedDelegate !== null) {
                $subResult = $this->delegate(
                    empresa: $empresa,
                    supervisor: $delegate,
                    parentRun: $childRun,
                    delegateAgentId: (int) ($requestedDelegate['agent_id'] ?? 0),
                    task: [
                        'objetivo' => (string) ($requestedDelegate['objetivo'] ?? ''),
                        'contexto' => (string) ($requestedDelegate['contexto'] ?? ''),
                    ],
                    conversation: $conversation,
                    visitedAgentIds: $visited,
                    currentDepth: $depth,
                    maxDepth: $maxDepth,
                    supervisorAuthorizedTools: $effectiveToolNames,
                    deadlineNs: $deadlineNs,
                );

                $extra .= "\n\nResultado da sub-delegação: " . json_encode([
                    'status' => $subResult->status,
                    'result' => $subResult->result_payload,
                    'error' => $subResult->erro,
                ], JSON_UNESCAPED_UNICODE);

                continue;
            }

            break;
        }

        if (!is_array($reply) || !is_string($reply['resumo'] ?? null)) {
            throw new \RuntimeException('invalid_delegate_response');
        }

        $dados = json_decode((string) ($reply['dados_json'] ?? '{}'), true);

        return [
            'resumo' => mb_substr(trim($reply['resumo']), 0, 1000),
            'dados' => is_array($dados) ? $dados : [],
            'precisa_humano' => (bool) ($reply['precisa_humano'] ?? false),
            'confianca' => in_array($reply['confianca'] ?? '', ['alta', 'media', 'baixa'], true) ? $reply['confianca'] : 'media',
        ];
    }

    /** @return \Illuminate\Support\Collection<int, Tool> */
    private function authorizedToolsFor(Agent $agent, array $config): \Illuminate\Support\Collection
    {
        $configured = is_array($config['ferramentas'] ?? null) ? array_values(array_filter($config['ferramentas'], 'is_string')) : [];
        if ($configured === []) {
            return collect();
        }

        $attachedIds = DB::table('agent_tools')
            ->where('agent_id', $agent->id)
            ->where('empresa_id', $agent->empresa_id)
            ->where('ativo', true)
            ->pluck('tool_id');

        if ($attachedIds->isEmpty()) {
            return collect();
        }

        return Tool::where('empresa_id', $agent->empresa_id)
            ->where('ativo', true)
            ->whereIn('id', $attachedIds)
            ->whereIn('name', $configured)
            ->get()
            ->reject(fn (Tool $tool) => $tool->isForbidden())
            ->values();
    }

    private function recordBlocked(
        Empresa $empresa,
        AgentRun $parentRun,
        Agent $supervisor,
        int $delegateAgentId,
        string $correlationId,
        int $depth,
        array $taskPayload,
        string $status,
        string $erro,
        int $latencyMs,
    ): AgentDelegation {
        return $this->recordFinal(
            empresa: $empresa,
            parentRun: $parentRun,
            childRun: null,
            supervisor: $supervisor,
            delegateAgentId: $delegateAgentId,
            correlationId: $correlationId,
            depth: $depth,
            taskPayload: $taskPayload,
            resultPayload: null,
            status: $status,
            erro: $erro,
            latencyMs: $latencyMs,
        );
    }

    private function recordFinal(
        Empresa $empresa,
        AgentRun $parentRun,
        ?AgentRun $childRun,
        Agent $supervisor,
        int $delegateAgentId,
        string $correlationId,
        int $depth,
        array $taskPayload,
        ?array $resultPayload,
        string $status,
        ?string $erro,
        int $latencyMs,
    ): AgentDelegation {
        $delegation = AgentDelegation::create([
            'empresa_id' => $empresa->id,
            'parent_run_id' => $parentRun->id,
            'child_run_id' => $childRun?->id,
            'supervisor_agent_id' => $supervisor->id,
            'delegate_agent_id' => $delegateAgentId,
            'correlation_id' => $correlationId,
            'depth' => $depth,
            'task_payload' => $taskPayload,
            'result_payload' => $resultPayload,
            'status' => $status,
            'erro' => $erro,
            'latencia_ms' => $latencyMs,
        ]);

        if ($status === AgentDelegation::STATUS_SUCCEEDED) {
            $this->ledger->record(
                empresa: $empresa,
                idempotencyKey: "delegation:{$delegation->id}",
                metric: UsageRecord::METRIC_DELEGATION,
                quantity: 1,
                unitCostUsd: (float) ($childRun?->custo_usd ?? 0.0),
                agentId: $delegateAgentId,
                model: $childRun?->modelo,
                correlationId: $correlationId,
                metadata: ['supervisor_agent_id' => $supervisor->id, 'depth' => $depth],
            );
        }

        $this->audit->record(
            action: $status === AgentDelegation::STATUS_SUCCEEDED ? 'agent.delegation_succeeded' : 'agent.delegation_blocked',
            empresa: $empresa,
            targetType: 'agent_delegation',
            targetId: $delegation->id,
            context: [
                'supervisor_agent_id' => $supervisor->id,
                'delegate_agent_id' => $delegateAgentId,
                'depth' => $depth,
                'status' => $status,
                'erro' => $erro,
            ],
            correlationId: $correlationId,
        );

        return $delegation;
    }
}
