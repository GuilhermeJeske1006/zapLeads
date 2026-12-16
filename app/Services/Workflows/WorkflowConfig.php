<?php

namespace App\Services\Workflows;

use InvalidArgumentException;

/** Validates and normalizes JSON workflow definitions with deterministic transitions and loop/duration limits. */
final class WorkflowConfig
{
    public const STEP_TYPES = ['condition', 'action', 'tool', 'ai_decision', 'wait', 'approval', 'handoff', 'end'];

    public const OPERATORS = ['eq', 'neq', 'in', 'contains', 'contains_word', 'gt', 'gte', 'lt', 'lte', 'exists'];

    public const ACTIONS = ['set_state', 'set_lead_status', 'set_custom_field', 'log_note', 'notify_team'];

    /** @return array<string, mixed> */
    public static function normalize(array $definition): array
    {
        $steps = $definition['steps'] ?? null;
        if (!is_array($steps) || $steps === []) {
            throw new InvalidArgumentException('Workflow precisa definir ao menos um passo em steps.');
        }

        $entryStep = (string) ($definition['entry_step'] ?? '');
        if ($entryStep === '' || !isset($steps[$entryStep])) {
            throw new InvalidArgumentException('entry_step inválido ou ausente em steps.');
        }

        $normalizedSteps = [];
        $stepIds = array_keys($steps);

        foreach ($steps as $id => $step) {
            if (!is_string($id) || !preg_match('/^[a-z0-9_-]{1,64}$/', $id) || !is_array($step)) {
                throw new InvalidArgumentException("Identificador de passo inválido: {$id}");
            }
            $type = (string) ($step['type'] ?? '');
            if (!in_array($type, self::STEP_TYPES, true)) {
                throw new InvalidArgumentException("Tipo de passo inválido em {$id}: {$type}");
            }

            $normalizedSteps[$id] = self::validateStep($id, $type, $step, $stepIds);
        }

        $normalized = [
            'entry_step' => $entryStep,
            'max_steps' => max(1, min(30, (int) ($definition['max_steps'] ?? 15))),
            'max_duration_minutes' => max(1, min(43200, (int) ($definition['max_duration_minutes'] ?? 10080))),
            'steps' => $normalizedSteps,
        ];

        foreach ($normalizedSteps as $id => $step) {
            $position = $definition['layout'][$id] ?? null;
            if (is_array($position) && is_numeric($position['x'] ?? null) && is_numeric($position['y'] ?? null)) {
                $normalized['layout'][$id] = [
                    'x' => (int) max(0, min(50000, $position['x'])),
                    'y' => (int) max(0, min(50000, $position['y'])),
                ];
            }
        }

        return $normalized;
    }

    /** @param list<string> $stepIds */
    private static function validateStep(string $id, string $type, array $step, array $stepIds): array
    {
        $assertTarget = static function (?string $target, string $label) use ($id, $stepIds): string {
            if ($target === null || $target === '' || !in_array($target, $stepIds, true)) {
                throw new InvalidArgumentException("Destino {$label} inválido no passo {$id}.");
            }

            return $target;
        };

        return match ($type) {
            'condition' => [
                'type' => 'condition',
                'field' => self::requireString($step['field'] ?? null, "{$id}.field"),
                'op' => in_array((string) ($step['op'] ?? ''), self::OPERATORS, true)
                    ? (string) $step['op']
                    : throw new InvalidArgumentException("Operador inválido no passo {$id}."),
                'value' => $step['value'] ?? null,
                'then' => $assertTarget($step['then'] ?? null, 'then'),
                'else' => $assertTarget($step['else'] ?? null, 'else'),
            ],
            'action' => [
                'type' => 'action',
                'action' => in_array((string) ($step['action'] ?? ''), self::ACTIONS, true)
                    ? (string) $step['action']
                    : throw new InvalidArgumentException("Ação inválida no passo {$id}."),
                'params' => is_array($step['params'] ?? null) ? $step['params'] : [],
                'next' => $assertTarget($step['next'] ?? null, 'next'),
            ],
            'tool' => self::validateToolStep($id, $step, $assertTarget),
            'ai_decision' => self::validateAiDecision($id, $step, $assertTarget),
            'wait' => [
                'type' => 'wait',
                'minutes' => max(1, min(43200, (int) ($step['minutes'] ?? 60))),
                'next' => $assertTarget($step['next'] ?? null, 'next'),
            ],
            'approval' => [
                'type' => 'approval',
                'prompt' => mb_substr(trim((string) ($step['prompt'] ?? 'Aprovação necessária')), 0, 300),
                'next' => $assertTarget($step['next'] ?? null, 'next'),
            ],
            'handoff' => [
                'type' => 'handoff',
                'motivo' => mb_substr(trim((string) ($step['motivo'] ?? '')), 0, 200),
                'mensagem' => mb_substr(trim((string) ($step['mensagem'] ?? '')), 0, 400),
            ],
            'end' => ['type' => 'end'],
        };
    }

    private static function validateToolStep(string $id, array $step, callable $assertTarget): array
    {
        $toolName = self::requireString($step['tool'] ?? null, "{$id}.tool");
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $toolName)) {
            throw new InvalidArgumentException("Nome de ferramenta inválido no passo {$id}: {$toolName}");
        }

        $inputMap = [];
        if (isset($step['input_map']) && is_array($step['input_map'])) {
            foreach ($step['input_map'] as $param => $statePath) {
                if (is_string($param) && trim($param) !== '' && is_string($statePath) && trim($statePath) !== '') {
                    $inputMap[trim($param)] = trim($statePath);
                }
            }
        }

        $staticInput = is_array($step['static_input'] ?? null) ? $step['static_input'] : [];
        $saveTo = isset($step['save_to']) && is_string($step['save_to']) && trim($step['save_to']) !== ''
            ? mb_substr(trim($step['save_to']), 0, 64)
            : 'tool_result';

        $onError = isset($step['on_error']) && is_string($step['on_error']) && trim($step['on_error']) !== ''
            ? $assertTarget(trim($step['on_error']), 'on_error')
            : null;

        return [
            'type' => 'tool',
            'tool' => $toolName,
            'agent_id' => isset($step['agent_id']) && is_numeric($step['agent_id']) ? (int) $step['agent_id'] : null,
            'input_map' => $inputMap,
            'static_input' => $staticInput,
            'save_to' => $saveTo,
            'next' => $assertTarget($step['next'] ?? null, 'next'),
            'on_error' => $onError,
        ];
    }

    private static function validateAiDecision(string $id, array $step, callable $assertTarget): array
    {
        $prompt = self::requireString($step['prompt'] ?? null, "{$id}.prompt");
        $routes = $step['routes'] ?? null;
        if (!is_array($routes) || $routes === []) {
            throw new InvalidArgumentException("Passo ai_decision {$id} exige routes.");
        }
        $cleanRoutes = [];
        foreach ($routes as $choice => $target) {
            if (!is_string($choice) || trim($choice) === '') {
                throw new InvalidArgumentException("Escolha inválida em {$id}.routes.");
            }
            $cleanRoutes[$choice] = $assertTarget(is_string($target) ? $target : null, "routes.{$choice}");
        }

        $normalized = [
            'type' => 'ai_decision',
            'prompt' => mb_substr($prompt, 0, 1000),
            'routes' => $cleanRoutes,
            'fallback_step' => $assertTarget($step['fallback_step'] ?? null, 'fallback_step'),
        ];

        if (isset($step['agent_id'])) {
            $agentId = filter_var($step['agent_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($agentId === false) {
                throw new InvalidArgumentException("Agente inválido no passo {$id}.");
            }
            $normalized['agent_id'] = $agentId;
        }
        if (is_string($step['save_to'] ?? null) && trim($step['save_to']) !== '') {
            $normalized['save_to'] = mb_substr(trim($step['save_to']), 0, 64);
        }

        return $normalized;
    }

    private static function requireString(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("{$field} é obrigatório.");
        }

        return trim($value);
    }
}
