<?php

namespace App\Services\Tools;

use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\User;
use App\Services\Agency\ProjectDeployment;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Support\Net\SafeHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Policy enforcement and execution gateway for all agent tool invocations.
 * Enforces tenant isolation, agent-tool binding, JSON Schema, idempotency, human approval
 * (bound to exact payload hash with TTL), SSRF-safe HTTP egress and redacted audit logging.
 */
class ToolExecutor
{
    public const APPROVAL_TTL_MINUTES = 30;

    public const CLAIM_TIMEOUT_MINUTES = 5;

    public function __construct(
        private readonly SafeHttp $http,
        private readonly InternalToolHandler $internal,
    ) {}

    public function execute(
        Empresa $empresa,
        Agent $agent,
        string $toolName,
        array $input,
        ?Conversation $conversation = null,
        ?AgentRun $agentRun = null,
        ?string $idempotencyKey = null,
        ?ApprovalRequest $approval = null,
    ): ToolRun {
        $payloadHash = self::hashPayload($input);
        $redactedInput = LogRedactor::redact($input);

        // 1. Tenant isolation on Agent and Conversation.
        if ((int) $agent->empresa_id !== (int) $empresa->id) {
            return $this->recordBlocked($empresa, $agent, null, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'cross_tenant_agent');
        }
        if ($conversation !== null && (int) $conversation->empresa_id !== (int) $empresa->id) {
            return $this->recordBlocked($empresa, $agent, null, $toolName, $payloadHash, $redactedInput, null, $agentRun, 'cross_tenant_conversation');
        }

        // 1b. Operational kill switch check.
        if (app(KillSwitchService::class)->isHalted($empresa, KillSwitchService::SCOPE_TOOLS)) {
            return $this->recordBlocked($empresa, $agent, null, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'kill_switch_active');
        }

        // 2. Lookup tenant-owned active Tool.
        $tool = Tool::where('empresa_id', $empresa->id)
            ->where('name', $toolName)
            ->where('ativo', true)
            ->first();

        if (!$tool) {
            return $this->recordBlocked($empresa, $agent, null, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'tool_not_found');
        }

        // 2b. Money, contracts, fiscal and admin tools never run from an agent, with or without approval.
        if ($tool->isForbidden()) {
            return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'tool_forbidden');
        }

        if ($tool->isWrite() && !app(ProjectDeployment::class)->permitsAutomation($empresa, KillSwitchService::SCOPE_TOOLS)) {
            return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'project_operation_blocked');
        }

        // 3. Verify explicit active Agent <-> Tool authorization in the same tenant.
        $authorized = DB::table('agent_tools')
            ->where('agent_id', $agent->id)
            ->where('tool_id', $tool->id)
            ->where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->exists();

        if (!$authorized) {
            return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'tool_not_authorized');
        }

        // 4. Validate input against strict JSON Schema.
        $schemaErrors = JsonSchemaValidator::validate($input, $tool->input_schema);
        if ($schemaErrors !== []) {
            return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'invalid_input: ' . implode('; ', $schemaErrors));
        }

        $blocked = fn (string $reason) => $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, $reason);
        $key = $tool->isWrite() ? trim($idempotencyKey ?? '') : null;
        if ($key === '' || ($key !== null && strlen($key) > 120)) {
            return $blocked($key === '' ? 'idempotency_key_required' : 'invalid_idempotency_key');
        }

        $attributes = [
            'empresa_id' => $empresa->id,
            'agent_id' => $agent->id,
            'agent_run_id' => $agentRun?->id,
            'tool_id' => $tool->id,
            'conversation_id' => $conversation?->id,
            'tool_name' => $tool->name,
            'payload_hash' => $payloadHash,
            'input_redacted' => $redactedInput,
        ];
        $run = null;
        if ($tool->needsApproval()) {
            if ($approval === null) {
                return $this->requestApproval($attributes, $input, $key, $blocked);
            }
            if ((int) $approval->agent_id !== (int) $agent->id || $approval->conversation_id !== $conversation?->id) {
                return $blocked('approval_context_mismatch');
            }

            $approvalError = $this->validateApproval($approval, $empresa, $tool, $payloadHash);
            if ($approvalError !== null) {
                return $blocked($approvalError);
            }
            $waiting = $approval->toolRun;
            if ($waiting?->idempotency_key !== null) {
                $run = $waiting;
                $key = $run->idempotency_key;
                $claimed = ToolRun::whereKey($run->id)->where('status', ToolRun::STATUS_WAITING_APPROVAL)
                    ->update(['status' => ToolRun::STATUS_RUNNING]);
                if (!$claimed) {
                    return $this->replay($run->refresh(), $attributes, $blocked);
                }
            } else {
                $key = "approval:{$approval->id}";
            }
        }

        if ($key !== null && $run === null) {
            $run = ToolRun::firstOrCreate(
                ['empresa_id' => $empresa->id, 'idempotency_key' => $key],
                $attributes + ['status' => ToolRun::STATUS_RUNNING],
            );
            if (!$run->wasRecentlyCreated) {
                return $this->replay($run, $attributes, $blocked);
            }
        }

        $start = hrtime(true);
        try {
            if ($tool->handler_type === Tool::HANDLER_INTERNAL) {
                $result = $this->internal->handle((string) ($tool->operation['action'] ?? ''), $empresa, $input, $conversation);
                $outcome = [
                    'status' => $result['ok'] ? ToolRun::STATUS_SUCCEEDED : ToolRun::STATUS_FAILED,
                    'output_redacted' => LogRedactor::redact($result['data']),
                    'erro' => $result['error'],
                ];
            } else {
                $outcome = $this->executeHttp($empresa, $tool, $input, $key);
            }
            $outcome['latencia_ms'] = (int) ((hrtime(true) - $start) / 1_000_000);

            if ($run) {
                $run->fill($outcome);
                if ($outcome['status'] === ToolRun::STATUS_BLOCKED && $approval === null) {
                    $run->idempotency_key = null;
                }
                ToolRun::whereKey($run->id)->where('status', ToolRun::STATUS_RUNNING)->update($run->getDirty());
                $run->refresh();
            } else {
                $run = ToolRun::create($attributes + $outcome);
            }

            if ($approval !== null && $run->status === ToolRun::STATUS_SUCCEEDED) {
                $approval->update(['status' => ApprovalRequest::STATUS_EXECUTED]);
            }

            return $run;
        } catch (\Throwable $error) {
            if ($run) {
                ToolRun::whereKey($run->id)->where('status', ToolRun::STATUS_RUNNING)
                    ->update(['status' => ToolRun::STATUS_AMBIGUOUS, 'erro' => 'execution_interrupted']);
            }

            throw $error;
        }
    }

    private function replay(ToolRun $run, array $attributes, callable $blocked): ToolRun
    {
        if ($run->tool_id !== $attributes['tool_id']
            || $run->agent_id !== $attributes['agent_id']
            || $run->conversation_id !== $attributes['conversation_id']
            || !hash_equals($run->payload_hash, $attributes['payload_hash'])) {
            return $blocked('idempotency_payload_mismatch');
        }

        if ($run->status === ToolRun::STATUS_RUNNING && $run->updated_at->lt(now()->subMinutes(self::CLAIM_TIMEOUT_MINUTES))) {
            ToolRun::whereKey($run->id)->where('status', ToolRun::STATUS_RUNNING)
                ->where('updated_at', $run->updated_at)
                ->update(['status' => ToolRun::STATUS_AMBIGUOUS, 'erro' => 'execution_interrupted']);
            $run->refresh();
        }

        return match ($run->status) {
            ToolRun::STATUS_RUNNING => $blocked('execution_in_progress'),
            ToolRun::STATUS_AMBIGUOUS => $blocked('ambiguous_requires_reconciliation'),
            default => $run,
        };
    }

    public function recoverInterrupted(): int
    {
        return ToolRun::where('status', ToolRun::STATUS_RUNNING)
            ->where('updated_at', '<', now()->subMinutes(self::CLAIM_TIMEOUT_MINUTES))
            ->update(['status' => ToolRun::STATUS_AMBIGUOUS, 'erro' => 'execution_interrupted']);
    }

    /**
     * Executes a previously approved ApprovalRequest after revalidating tenant ownership,
     * approval status, TTL, and exact SHA-256 payload hash.
     */
    public function executeApproved(ApprovalRequest $approval, User $actor): ToolRun
    {
        $approval->refresh();
        if (!$actor->isMasterAdmin() && !$actor->belongsToEmpresa((int) $approval->empresa_id)) {
            throw new InvalidArgumentException('Usuário sem permissão para executar aprovações desta empresa.');
        }

        if ($approval->status === ApprovalRequest::STATUS_EXECUTED) {
            $recorded = ToolRun::where('empresa_id', $approval->empresa_id)
                ->where('idempotency_key', "approval:{$approval->id}")->first() ?? $approval->toolRun;
            if ($recorded?->status === ToolRun::STATUS_SUCCEEDED) {
                return $recorded;
            }
        }

        if ($approval->status !== ApprovalRequest::STATUS_APPROVED) {
            throw new InvalidArgumentException("Solicitação precisa estar aprovada para executar (atual: {$approval->status}).");
        }

        $empresa = Empresa::findOrFail($approval->empresa_id);
        $tool = Tool::where('empresa_id', $empresa->id)->findOrFail($approval->tool_id);
        $agent = Agent::where('empresa_id', $empresa->id)->findOrFail($approval->agent_id);
        $conversation = $approval->conversation_id
            ? Conversation::where('empresa_id', $empresa->id)->find($approval->conversation_id)
            : null;
        $agentRun = $approval->toolRun?->agent_run_id
            ? AgentRun::where('empresa_id', $empresa->id)->find($approval->toolRun->agent_run_id)
            : null;
        $payload = is_array($approval->payload_snapshot) ? $approval->payload_snapshot : [];
        $encryptedKey = "approval_raw_payload:{$approval->id}";
        $encrypted = Cache::get($encryptedKey);
        if (is_string($encrypted) && $encrypted !== '') {
            try {
                $decoded = json_decode(Crypt::decryptString($encrypted), true);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            } catch (\Throwable) {
                // Fall back to snapshot if encrypted cache cannot be decrypted.
            }
        }

        $run = $this->execute(
            empresa: $empresa,
            agent: $agent,
            toolName: $tool->name,
            input: $payload,
            conversation: $conversation,
            agentRun: $agentRun,
            idempotencyKey: "approval:{$approval->id}",
            approval: $approval,
        );

        if ($run->status === ToolRun::STATUS_SUCCEEDED) {
            Cache::forget($encryptedKey);
        }

        app(AuditLogger::class)->record(
            action: 'approval.executed',
            actor: $actor,
            empresa: $empresa,
            targetType: 'approval_request',
            targetId: $approval->id,
            context: [
                'tool_name' => $tool->name,
                'tool_run_id' => $run->id,
                'status' => $run->status,
            ],
        );

        return $run;
    }

    /**
     * Reconciles an ambiguous write ToolRun after human verification.
     * - succeeded: keeps idempotency_key so retries never duplicate the write.
     * - failed: releases idempotency_key so a controlled retry is allowed.
     */
    public function reconcileAmbiguous(ToolRun $run, string $outcome, User $actor, ?string $note = null): ToolRun
    {
        $run->refresh();
        if (!$actor->isMasterAdmin() && !$actor->belongsToEmpresa((int) $run->empresa_id)) {
            throw new InvalidArgumentException('Usuário sem permissão para reconciliar execuções desta empresa.');
        }

        if ($run->status !== ToolRun::STATUS_AMBIGUOUS) {
            throw new InvalidArgumentException("Apenas execuções ambíguas podem ser reconciliadas (atual: {$run->status}).");
        }

        if (!in_array($outcome, [ToolRun::STATUS_SUCCEEDED, ToolRun::STATUS_FAILED], true)) {
            throw new InvalidArgumentException('Resultado de reconciliação deve ser succeeded ou failed.');
        }

        $previousKey = $run->idempotency_key;
        $cleanNote = $note !== null && trim($note) !== ''
            ? mb_substr((string) LogRedactor::redact(trim($note)), 0, 260)
            : null;

        $reconciled = ToolRun::whereKey($run->id)->where('status', ToolRun::STATUS_AMBIGUOUS)->update([
            'status' => $outcome,
            'idempotency_key' => $outcome === ToolRun::STATUS_FAILED ? null : $previousKey,
            'erro' => $outcome === ToolRun::STATUS_SUCCEEDED
                ? null
                : ($cleanNote ? "reconciled_failed: {$cleanNote}" : 'reconciled_failed'),
        ]);

        if (!$reconciled) {
            return $run->refresh();
        }

        $empresa = Empresa::find($run->empresa_id);
        app(AuditLogger::class)->record(
            action: 'tool_run.reconciled',
            actor: $actor,
            empresa: $empresa,
            targetType: 'tool_run',
            targetId: $run->id,
            context: [
                'tool_name' => $run->tool_name,
                'outcome' => $outcome,
                'previous_idempotency_key' => $previousKey,
                'note' => $cleanNote,
            ],
        );

        return $run->refresh();
    }

    /** Canonical SHA-256 hash of tool parameters for approval binding and idempotency matching. */
    public static function hashPayload(array $payload): string
    {
        $sorted = self::sortRecursive($payload);

        return hash('sha256', json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** Validate a saved tool with example data, without loading credentials or contacting the provider. */
    public function previewHttp(Tool $tool, array $input): array
    {
        $errors = JsonSchemaValidator::validate($input, $tool->input_schema);
        if ($errors) {
            throw new \InvalidArgumentException(implode('; ', $errors));
        }
        [$path, $params] = $this->buildSafeUrl('', $tool->operation['path'], LogRedactor::redactPii($input), $tool->operation['mapping'] ?? []);
        if ($path === null) {
            throw new \InvalidArgumentException('Confira os parâmetros obrigatórios do caminho.');
        }
        $method = $tool->operation['method'];

        return ['method' => $method, 'path' => $path, ($method === 'GET' ? 'query' : 'json') => LogRedactor::redactPii($params)];
    }

    private function executeHttp(Empresa $empresa, Tool $tool, array $input, ?string $idempotencyKey): array
    {
        $integration = Integration::where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->find($tool->integration_id);

        if (!$integration) {
            return ['status' => ToolRun::STATUS_BLOCKED, 'erro' => 'integration_not_available'];
        }

        $method = strtoupper((string) ($tool->operation['method'] ?? 'GET'));
        [$url, $remainingInput] = $this->buildSafeUrl($integration->base_url, (string) ($tool->operation['path'] ?? '/'), $input, $tool->operation['mapping'] ?? []);

        if ($url === null) {
            return ['status' => ToolRun::STATUS_BLOCKED, 'erro' => 'invalid_url_construction'];
        }

        $headers = $integration->authHeaders();
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $response = $this->http->request(
            method: $method,
            url: $url,
            headers: $headers,
            query: $method === 'GET' ? $remainingInput : [],
            json: $method !== 'GET' ? $remainingInput : null,
            timeout: $tool->timeout_seconds,
            requireHttps: true,
        );

        $status = match (true) {
            $response['ok'] => ToolRun::STATUS_SUCCEEDED,
            ($response['blocked'] ?? false) === true => ToolRun::STATUS_BLOCKED,
            $tool->isWrite() && (($response['ambiguous'] ?? false) || $response['status'] === 408
                || $response['status'] >= 500) => ToolRun::STATUS_AMBIGUOUS,
            default => ToolRun::STATUS_FAILED,
        };

        $decoded = json_decode($response['body'], true);
        $output = is_array($decoded) ? $decoded : ['raw' => $response['body']];
        if ($response['ok'] && ($mapping = $tool->operation['response_mapping'] ?? [])) {
            // Redact before aliasing so a renamed secret cannot evade masking.
            $source = LogRedactor::redact($output);
            $output = [];
            foreach ($mapping as $alias => $path) {
                $output[$alias] = \Illuminate\Support\Arr::get($source, $path);
            }
        }

        return [
            'output_redacted' => LogRedactor::redact($output),
            'status' => $status,
            'erro' => $response['error'] ? mb_substr((string) LogRedactor::redact($response['error']), 0, 300) : null,
            'http_status' => $response['status'],
        ];
    }

    /**
     * Interpolates {param} placeholders safely using rawurlencode and prevents path traversal.
     *
     * @return array{0: ?string, 1: array<string, mixed>}
     */
    private function buildSafeUrl(string $baseUrl, string $pathTemplate, array $input, array $mapping = []): array
    {
        $remaining = [];
        foreach ($input as $key => $value) {
            $remaining[$mapping[$key] ?? $key] = $value;
        }
        $missing = false;
        $resolvedPath = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function (array $match) use (&$remaining, &$missing) {
            $key = $match[1];
            if (!array_key_exists($key, $remaining) || !is_scalar($remaining[$key]) || (string) $remaining[$key] === '') {
                $missing = true;
                return '';
            }
            $val = (string) $remaining[$key];
            unset($remaining[$key]);

            return rawurlencode($val);
        }, $pathTemplate);

        if ($missing || !is_string($resolvedPath) || str_contains($resolvedPath, '..') || str_contains($resolvedPath, '://')) {
            return [null, $input];
        }

        return [rtrim($baseUrl, '/') . '/' . ltrim($resolvedPath, '/'), $remaining];
    }

    private function requestApproval(array $attributes, array $input, ?string $key, callable $blocked): ToolRun
    {
        return DB::transaction(function () use ($attributes, $input, $key, $blocked) {
            $pending = $attributes + ['status' => ToolRun::STATUS_WAITING_APPROVAL];
            $run = $key === null ? ToolRun::create($pending) : ToolRun::firstOrCreate(
                ['empresa_id' => $attributes['empresa_id'], 'idempotency_key' => $key],
                $pending,
            );
            if (!$run->wasRecentlyCreated) {
                return $this->replay($run, $attributes, $blocked);
            }

            $approval = ApprovalRequest::create([
                'empresa_id' => $run->empresa_id,
                'tool_run_id' => $run->id,
                'tool_id' => $run->tool_id,
                'agent_id' => $run->agent_id,
                'conversation_id' => $run->conversation_id,
                'payload_hash' => $run->payload_hash,
                'payload_snapshot' => LogRedactor::redact($input),
                'status' => ApprovalRequest::STATUS_PENDING,
                'expires_at' => now()->addMinutes(self::APPROVAL_TTL_MINUTES),
            ]);

            if ($approval->payload_snapshot !== $input) {
                Cache::put(
                    "approval_raw_payload:{$approval->id}",
                    Crypt::encryptString((string) json_encode($input, JSON_UNESCAPED_UNICODE)),
                    now()->addMinutes(self::APPROVAL_TTL_MINUTES + 5),
                );
            }

            return $run->load('approvalRequest');
        });
    }

    private function validateApproval(ApprovalRequest $approval, Empresa $empresa, Tool $tool, string $payloadHash): ?string
    {
        $approval->refresh();

        if ((int) $approval->empresa_id !== (int) $empresa->id) {
            return 'approval_cross_tenant';
        }
        if ((int) $approval->tool_id !== (int) $tool->id) {
            return 'approval_tool_mismatch';
        }
        if ($approval->status !== ApprovalRequest::STATUS_APPROVED) {
            return 'approval_not_approved';
        }
        if ($approval->isExpired()) {
            $approval->update(['status' => ApprovalRequest::STATUS_EXPIRED]);

            return 'approval_expired';
        }
        if (!$approval->matchesPayloadHash($payloadHash)) {
            return 'approval_payload_mismatch';
        }

        return null;
    }

    private function recordBlocked(
        Empresa $empresa,
        Agent $agent,
        ?Tool $tool,
        string $toolName,
        string $payloadHash,
        mixed $redactedInput,
        ?Conversation $conversation,
        ?AgentRun $agentRun,
        string $reason,
    ): ToolRun {
        return ToolRun::create([
            'empresa_id' => $empresa->id,
            'agent_id' => $agent->id,
            'agent_run_id' => $agentRun?->id,
            'tool_id' => $tool?->id,
            'conversation_id' => $conversation?->id,
            'tool_name' => $toolName,
            'idempotency_key' => null,
            'payload_hash' => $payloadHash,
            'input_redacted' => $redactedInput,
            'output_redacted' => null,
            'status' => ToolRun::STATUS_BLOCKED,
            'erro' => mb_substr($reason, 0, 300),
        ]);
    }

    private static function sortRecursive(array $data): array
    {
        if (!array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::sortRecursive($v);
            }
        }

        return $data;
    }
}
