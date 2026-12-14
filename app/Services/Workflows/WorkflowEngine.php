<?php

namespace App\Services\Workflows;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\AIService;
use App\Services\Costs\UsageMeter;
use App\Services\Operations\KillSwitchService;
use App\Services\Tenancy\TenantContext;
use App\Services\Templates\CustomFieldService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Deterministic workflow state machine with persisted checkpoints, wait/resume, approval pauses,
 * handoff, cancellation, loop bounds and duration caps.
 */
class WorkflowEngine
{
    public function __construct(
        private readonly AIService $ai,
        private readonly CustomFieldService $customFields,
    ) {}

    public function enabledFor(?Empresa $empresa): bool
    {
        if (!(bool) config('agents.workflows_enabled') || $empresa === null) {
            return false;
        }

        return !app(KillSwitchService::class)->isHalted($empresa, KillSwitchService::SCOPE_WORKFLOWS);
    }

    /**
     * Dispatches or resumes tenant workflows triggered by an inbound non-prospect message.
     * Opt-in via AGENT_WORKFLOWS_ENABLED; never throws to avoid breaking conversation replies.
     *
     * @return array{executed: int, handoff: bool, run_ids: list<int>}
     */
    public function dispatchForMessage(
        Empresa $empresa,
        Conversation $conversation,
        string $incomingText,
        ?Lead $lead = null,
    ): array {
        if (!$this->enabledFor($empresa) || (int) $conversation->empresa_id !== (int) $empresa->id) {
            return ['executed' => 0, 'handoff' => false, 'run_ids' => []];
        }

        $executed = 0;
        $handoff = false;
        $runIds = [];
        $openStatuses = [
            WorkflowRun::STATUS_RUNNING,
            WorkflowRun::STATUS_WAITING,
            WorkflowRun::STATUS_WAITING_APPROVAL,
            WorkflowRun::STATUS_WAITING_HUMAN,
        ];

        $resumedWorkflowIds = [];
        $waitingRuns = WorkflowRun::where('empresa_id', $empresa->id)
            ->where('conversation_id', $conversation->id)
            ->where('status', WorkflowRun::STATUS_WAITING)
            ->orderBy('id')
            ->get();

        foreach ($waitingRuns as $waitingRun) {
            try {
                $updated = $this->resume($waitingRun, [
                    'message' => $incomingText,
                    'last_message' => $incomingText,
                ]);
                $resumedWorkflowIds[] = (int) $updated->workflow_id;
                $runIds[] = (int) $updated->id;
                $executed++;
                if ($updated->status === WorkflowRun::STATUS_WAITING_HUMAN) {
                    $handoff = true;
                }
            } catch (\Throwable $e) {
                Log::warning('Workflow resume on message failed', [
                    'empresa_id' => $empresa->id,
                    'workflow_run_id' => $waitingRun->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $existingOpenWorkflowIds = WorkflowRun::where('empresa_id', $empresa->id)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', $openStatuses)
            ->pluck('workflow_id')
            ->map(fn ($id) => (int) $id)
            ->merge($resumedWorkflowIds)
            ->unique()
            ->all();

        $workflows = Workflow::where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->where('trigger_type', 'message.received')
            ->whereNotNull('published_version_id')
            ->when($existingOpenWorkflowIds !== [], fn ($q) => $q->whereNotIn('id', $existingOpenWorkflowIds))
            ->orderBy('id')
            ->get();

        foreach ($workflows as $workflow) {
            try {
                $run = $this->start(
                    empresa: $empresa,
                    workflow: $workflow,
                    initialState: [
                        'message' => $incomingText,
                        'last_message' => $incomingText,
                        'conversation_id' => $conversation->id,
                        'lead_id' => $lead?->id,
                    ],
                    conversation: $conversation,
                    lead: $lead,
                );
                $runIds[] = (int) $run->id;
                $executed++;
                if ($run->status === WorkflowRun::STATUS_WAITING_HUMAN) {
                    $handoff = true;
                }
            } catch (\Throwable $e) {
                Log::warning('Workflow start on message failed', [
                    'empresa_id' => $empresa->id,
                    'workflow_id' => $workflow->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['executed' => $executed, 'handoff' => $handoff, 'run_ids' => $runIds];
    }

    public function start(
        Empresa $empresa,
        Workflow $workflow,
        array $initialState = [],
        ?Conversation $conversation = null,
        ?Lead $lead = null,
    ): WorkflowRun {
        if ((int) $workflow->empresa_id !== (int) $empresa->id || !$workflow->ativo) {
            throw new InvalidArgumentException('Workflow indisponível para esta empresa.');
        }

        if (app(KillSwitchService::class)->isHalted($empresa, KillSwitchService::SCOPE_WORKFLOWS)) {
            throw new InvalidArgumentException('Kill switch ativo para workflows.');
        }

        $version = $workflow->publishedVersion();
        if (!$version) {
            throw new InvalidArgumentException('Workflow não possui versão publicada.');
        }

        $def = $version->definition;

        $run = WorkflowRun::create([
            'empresa_id' => $empresa->id,
            'workflow_id' => $workflow->id,
            'workflow_version_id' => $version->id,
            'conversation_id' => $conversation?->id,
            'lead_id' => $lead?->id,
            'correlation_id' => (string) Str::uuid(),
            'status' => WorkflowRun::STATUS_RUNNING,
            'current_step_id' => $def['entry_step'],
            'steps_executed' => 0,
            'state' => $initialState,
            'checkpoints' => [],
            'expires_at' => now()->addMinutes((int) ($def['max_duration_minutes'] ?? 10080)),
        ]);

        return $this->advance($run);
    }

    /** Resumes a waiting or waiting_approval run from its persisted checkpoint. */
    public function resume(WorkflowRun $run, array $input = []): WorkflowRun
    {
        $run->refresh();

        if (!in_array($run->status, [WorkflowRun::STATUS_WAITING, WorkflowRun::STATUS_WAITING_APPROVAL], true)) {
            return $run;
        }

        if (app(KillSwitchService::class)->isHalted($run->empresa, KillSwitchService::SCOPE_WORKFLOWS)) {
            return $run;
        }

        if ($run->expires_at && $run->expires_at->isPast()) {
            $run->update(['status' => WorkflowRun::STATUS_FAILED, 'erro' => 'max_duration_exceeded', 'resume_at' => null]);

            return $run->refresh();
        }

        $state = array_merge($run->state ?? [], $input);
        $run->update([
            'status' => WorkflowRun::STATUS_RUNNING,
            'state' => $state,
            'resume_at' => null,
        ]);

        return $this->advance($run->refresh());
    }

    public function cancel(WorkflowRun $run, ?string $reason = null): WorkflowRun
    {
        $run->refresh();
        if (in_array($run->status, [WorkflowRun::STATUS_SUCCEEDED, WorkflowRun::STATUS_FAILED, WorkflowRun::STATUS_CANCELLED], true)) {
            return $run;
        }

        $run->update([
            'status' => WorkflowRun::STATUS_CANCELLED,
            'resume_at' => null,
            'erro' => $reason ? mb_substr($reason, 0, 300) : null,
        ]);

        return $run->refresh();
    }

    /** Resumes all waiting runs whose resume_at is due. */
    public function resumeDueRuns(?Empresa $empresa = null): int
    {
        $count = 0;
        WorkflowRun::with('empresa')
            ->where('status', WorkflowRun::STATUS_WAITING)
            ->whereNotNull('resume_at')
            ->where('resume_at', '<=', now())
            ->when($empresa !== null, fn ($q) => $q->where('empresa_id', $empresa->id))
            ->orderBy('id')
            ->get()
            ->each(function (WorkflowRun $run) use (&$count) {
                if (!$run->empresa) {
                    return;
                }
                app(TenantContext::class)->runAs($run->empresa, fn () => $this->resume($run));
                $count++;
            });

        return $count;
    }

    private function advance(WorkflowRun $run): WorkflowRun
    {
        $version = $run->version;
        $def = $version->definition;
        $steps = $def['steps'];
        $maxSteps = (int) ($def['max_steps'] ?? 15);
        $state = $run->state ?? [];
        $checkpoints = $run->checkpoints ?? [];
        $executed = (int) $run->steps_executed;
        $currentId = $run->current_step_id;

        while ($currentId !== null) {
            if ($run->expires_at && $run->expires_at->isPast()) {
                $run->update([
                    'status' => WorkflowRun::STATUS_FAILED,
                    'erro' => 'max_duration_exceeded',
                    'state' => $state,
                    'checkpoints' => $checkpoints,
                    'steps_executed' => $executed,
                ]);

                return $run->refresh();
            }

            if ($executed >= $maxSteps) {
                $run->update([
                    'status' => WorkflowRun::STATUS_FAILED,
                    'erro' => 'max_steps_exceeded',
                    'state' => $state,
                    'checkpoints' => $checkpoints,
                    'steps_executed' => $executed,
                    'current_step_id' => $currentId,
                ]);

                return $run->refresh();
            }

            $step = $steps[$currentId] ?? null;
            if (!$step) {
                $run->update([
                    'status' => WorkflowRun::STATUS_FAILED,
                    'erro' => "step_not_found:{$currentId}",
                    'state' => $state,
                    'checkpoints' => $checkpoints,
                    'steps_executed' => $executed,
                ]);

                return $run->refresh();
            }

            $executed++;
            $type = $step['type'];
            $checkpoints[] = ['step' => $currentId, 'type' => $type, 'at' => now()->toIso8601String()];

            if ($type === 'condition') {
                $matched = $this->evaluateCondition($state, $step['field'], $step['op'], $step['value'] ?? null);
                $currentId = $matched ? $step['then'] : $step['else'];

                continue;
            }

            if ($type === 'action') {
                $state = $this->runAction($run, $step['action'], (array) ($step['params'] ?? []), $state);
                $currentId = $step['next'];

                continue;
            }

            if ($type === 'ai_decision') {
                $currentId = $this->runAiDecision($run, $step, $state);

                continue;
            }

            if ($type === 'wait') {
                $run->update([
                    'status' => WorkflowRun::STATUS_WAITING,
                    'current_step_id' => $step['next'],
                    'resume_at' => now()->addMinutes((int) $step['minutes']),
                    'state' => $state,
                    'checkpoints' => $checkpoints,
                    'steps_executed' => $executed,
                ]);

                return $run->refresh();
            }

            if ($type === 'approval') {
                $run->update([
                    'status' => WorkflowRun::STATUS_WAITING_APPROVAL,
                    'current_step_id' => $step['next'],
                    'state' => $state,
                    'checkpoints' => $checkpoints,
                    'steps_executed' => $executed,
                ]);

                return $run->refresh();
            }

            if ($type === 'handoff') {
                $run->conversation?->requestHuman();
                $run->update([
                    'status' => WorkflowRun::STATUS_WAITING_HUMAN,
                    'current_step_id' => null,
                    'state' => array_merge($state, ['handoff_motivo' => $step['motivo'] ?? '']),
                    'checkpoints' => $checkpoints,
                    'steps_executed' => $executed,
                ]);

                return $run->refresh();
            }

            // end
            $run->update([
                'status' => WorkflowRun::STATUS_SUCCEEDED,
                'current_step_id' => null,
                'state' => $state,
                'checkpoints' => $checkpoints,
                'steps_executed' => $executed,
            ]);

            return $run->refresh();
        }

        return $run->refresh();
    }

    private function evaluateCondition(array $state, string $field, string $op, mixed $expected): bool
    {
        $actual = Arr::get($state, $field);

        return match ($op) {
            'exists' => Arr::has($state, $field) && $actual !== null && $actual !== '',
            'eq' => $actual == $expected,
            'neq' => $actual != $expected,
            'in' => is_array($expected) && in_array($actual, $expected, false),
            'contains' => is_string($actual) && is_string($expected) && str_contains(mb_strtolower($actual), mb_strtolower($expected)),
            'gt' => is_numeric($actual) && is_numeric($expected) && $actual > $expected,
            'gte' => is_numeric($actual) && is_numeric($expected) && $actual >= $expected,
            'lt' => is_numeric($actual) && is_numeric($expected) && $actual < $expected,
            'lte' => is_numeric($actual) && is_numeric($expected) && $actual <= $expected,
            default => false,
        };
    }

    private function runAction(WorkflowRun $run, string $action, array $params, array $state): array
    {
        if ($action === 'set_state') {
            foreach ($params as $key => $val) {
                Arr::set($state, (string) $key, $val);
            }

            return $state;
        }

        if ($action === 'set_lead_status' && $run->lead_id && isset($params['status'])) {
            Lead::where('empresa_id', $run->empresa_id)->whereKey($run->lead_id)
                ->update(['status' => (string) $params['status']]);

            return $state;
        }

        if ($action === 'set_custom_field' && isset($params['entity_type'], $params['key'])) {
            $entityType = (string) $params['entity_type'];
            $entityId = $entityType === 'lead' ? $run->lead_id : $run->conversation_id;
            $empresa = Empresa::find($run->empresa_id);
            if ($empresa && $entityId) {
                $value = array_key_exists('from_state', $params)
                    ? Arr::get($state, (string) $params['from_state'])
                    : ($params['value'] ?? null);
                $this->customFields->set($empresa, $entityType, (int) $entityId, (string) $params['key'], $value);
            }

            return $state;
        }

        if ($action === 'log_note' && isset($params['note'])) {
            $notes = is_array($state['notes'] ?? null) ? $state['notes'] : [];
            $notes[] = (string) $params['note'];
            $state['notes'] = $notes;
        }

        return $state;
    }

    private function runAiDecision(WorkflowRun $run, array $step, array $state): string
    {
        $routes = $step['routes'];
        $choices = array_keys($routes);

        $schema = [
            'type' => 'object',
            'properties' => [
                'choice' => ['type' => 'string', 'enum' => $choices],
                'reason' => ['type' => 'string'],
            ],
            'required' => ['choice', 'reason'],
            'additionalProperties' => false,
        ];

        $prompt = $step['prompt'] . "\n\nEstado atual:\n" . json_encode($state, JSON_UNESCAPED_UNICODE);

        $answer = app(UsageMeter::class)->within(
            ['empresa_id' => $run->empresa_id, 'lead_id' => $run->lead_id, 'origem' => 'workflow'],
            fn () => $this->ai->structured('fast', 'Você classifica o estado de um workflow em uma única escolha válida.', $prompt, $schema, 512),
        );

        $choice = is_array($answer) && is_string($answer['choice'] ?? null) ? $answer['choice'] : null;

        return $choice !== null && isset($routes[$choice]) ? $routes[$choice] : $step['fallback_step'];
    }
}
