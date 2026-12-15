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

        // 5. Idempotency check for write operations.
        if ($tool->isWrite()) {
            $idempotencyKey = $idempotencyKey !== null ? trim($idempotencyKey) : null;
            if ($idempotencyKey === null || $idempotencyKey === '') {
                return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'idempotency_key_required');
            }

            $existing = ToolRun::where('empresa_id', $empresa->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if (!hash_equals($existing->payload_hash, $payloadHash)) {
                    return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'idempotency_payload_mismatch');
                }
                if ($existing->status === ToolRun::STATUS_SUCCEEDED) {
                    return $existing;
                }
                if ($existing->status === ToolRun::STATUS_AMBIGUOUS) {
                    return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, 'ambiguous_requires_reconciliation');
                }
            }
        } else {
            $idempotencyKey = null;
        }

        // 6. Approval policy for critical/approval-gated operations.
        if ($tool->needsApproval()) {
            if ($approval === null) {
                return $this->requestApproval($empresa, $agent, $tool, $payloadHash, $input, $redactedInput, $conversation, $agentRun);
            }

            $approvalError = $this->validateApproval($approval, $empresa, $tool, $payloadHash);
            if ($approvalError !== null) {
                return $this->recordBlocked($empresa, $agent, $tool, $toolName, $payloadHash, $redactedInput, $conversation, $agentRun, $approvalError);
            }
        }

        // 7. Execute tool through controlled egress or internal handler.
        $started = hrtime(true);
        $elapsed = fn () => (int) ((hrtime(true) - $started) / 1_000_000);

        if ($tool->handler_type === Tool::HANDLER_INTERNAL) {
            $result = $this->internal->handle((string) ($tool->operation['action'] ?? ''), $empresa, $input, $conversation);

            $run = ToolRun::create([
                'empresa_id' => $empresa->id,
                'agent_id' => $agent->id,
                'agent_run_id' => $agentRun?->id,
                'tool_id' => $tool->id,
                'conversation_id' => $conversation?->id,
                'tool_name' => $tool->name,
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $payloadHash,
                'input_redacted' => $redactedInput,
                'output_redacted' => LogRedactor::redact($result['data']),
                'status' => $result['ok'] ? ToolRun::STATUS_SUCCEEDED : ToolRun::STATUS_FAILED,
                'erro' => $result['error'],
                'latencia_ms' => $elapsed(),
            ]);

            if ($approval !== null && $result['ok']) {
                $approval->update(['status' => ApprovalRequest::STATUS_EXECUTED]);
            }

            return $run;
        }

        return $this->executeHttp($empresa, $agent, $tool, $input, $payloadHash, $redactedInput, $conversation, $agentRun, $idempotencyKey, $approval, $elapsed);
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

        Cache::forget($encryptedKey);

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

        $run->update([
            'status' => $outcome,
            'idempotency_key' => $outcome === ToolRun::STATUS_FAILED ? null : $previousKey,
            'erro' => $outcome === ToolRun::STATUS_SUCCEEDED
                ? null
                : ($cleanNote ? "reconciled_failed: {$cleanNote}" : 'reconciled_failed'),
        ]);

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

    private function executeHttp(
        Empresa $empresa,
        Agent $agent,
        Tool $tool,
        array $input,
        string $payloadHash,
        mixed $redactedInput,
        ?Conversation $conversation,
        ?AgentRun $agentRun,
        ?string $idempotencyKey,
        ?ApprovalRequest $approval,
        callable $elapsed,
    ): ToolRun {
        $integration = Integration::where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->find($tool->integration_id);

        if (!$integration) {
            return $this->recordBlocked($empresa, $agent, $tool, $tool->name, $payloadHash, $redactedInput, $conversation, $agentRun, 'integration_not_available');
        }

        $method = strtoupper((string) ($tool->operation['method'] ?? 'GET'));
        [$url, $remainingInput] = $this->buildSafeUrl($integration->base_url, (string) ($tool->operation['path'] ?? '/'), $input);

        if ($url === null) {
            return $this->recordBlocked($empresa, $agent, $tool, $tool->name, $payloadHash, $redactedInput, $conversation, $agentRun, 'invalid_url_construction');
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
            ($response['ambiguous'] ?? false) === true && $tool->isWrite() => ToolRun::STATUS_AMBIGUOUS,
            default => ToolRun::STATUS_FAILED,
        };

        $decoded = json_decode($response['body'], true);
        $output = is_array($decoded) ? $decoded : ['raw' => $response['body']];

        $run = ToolRun::create([
            'empresa_id' => $empresa->id,
            'agent_id' => $agent->id,
            'agent_run_id' => $agentRun?->id,
            'tool_id' => $tool->id,
            'conversation_id' => $conversation?->id,
            'tool_name' => $tool->name,
            'idempotency_key' => $status === ToolRun::STATUS_BLOCKED ? null : $idempotencyKey,
            'payload_hash' => $payloadHash,
            'input_redacted' => $redactedInput,
            'output_redacted' => LogRedactor::redact($output),
            'status' => $status,
            'erro' => $response['error'] ? mb_substr((string) LogRedactor::redact($response['error']), 0, 300) : null,
            'http_status' => $response['status'],
            'latencia_ms' => $elapsed(),
        ]);

        if ($approval !== null && $status === ToolRun::STATUS_SUCCEEDED) {
            $approval->update(['status' => ApprovalRequest::STATUS_EXECUTED]);
        }

        return $run;
    }

    /**
     * Interpolates {param} placeholders safely using rawurlencode and prevents path traversal.
     *
     * @return array{0: ?string, 1: array<string, mixed>}
     */
    private function buildSafeUrl(string $baseUrl, string $pathTemplate, array $input): array
    {
        $remaining = $input;
        $resolvedPath = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function (array $match) use (&$remaining) {
            $key = $match[1];
            if (!array_key_exists($key, $remaining) || !is_scalar($remaining[$key])) {
                return '';
            }
            $val = (string) $remaining[$key];
            unset($remaining[$key]);

            return rawurlencode($val);
        }, $pathTemplate);

        if (!is_string($resolvedPath) || str_contains($resolvedPath, '..') || str_contains($resolvedPath, '://')) {
            return [null, $input];
        }

        return [rtrim($baseUrl, '/') . '/' . ltrim($resolvedPath, '/'), $remaining];
    }

    private function requestApproval(
        Empresa $empresa,
        Agent $agent,
        Tool $tool,
        string $payloadHash,
        array $input,
        mixed $redactedInput,
        ?Conversation $conversation,
        ?AgentRun $agentRun,
    ): ToolRun {
        return DB::transaction(function () use ($empresa, $agent, $tool, $payloadHash, $input, $redactedInput, $conversation, $agentRun) {
            $run = ToolRun::create([
                'empresa_id' => $empresa->id,
                'agent_id' => $agent->id,
                'agent_run_id' => $agentRun?->id,
                'tool_id' => $tool->id,
                'conversation_id' => $conversation?->id,
                'tool_name' => $tool->name,
                'idempotency_key' => null,
                'payload_hash' => $payloadHash,
                'input_redacted' => $redactedInput,
                'output_redacted' => null,
                'status' => ToolRun::STATUS_WAITING_APPROVAL,
                'erro' => null,
            ]);

            $approval = ApprovalRequest::create([
                'empresa_id' => $empresa->id,
                'tool_run_id' => $run->id,
                'tool_id' => $tool->id,
                'agent_id' => $agent->id,
                'conversation_id' => $conversation?->id,
                'payload_hash' => $payloadHash,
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
