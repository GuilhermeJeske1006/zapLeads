<?php

namespace App\Services\Workflows;

use InvalidArgumentException;

/** Validates and normalizes JSON workflow definitions with deterministic transitions and loop/duration limits. */
final class WorkflowConfig
{
    public const STEP_TYPES = ['condition', 'action', 'ai_decision', 'wait', 'approval', 'handoff', 'end'];

    public const OPERATORS = ['eq', 'neq', 'in', 'contains', 'gt', 'gte', 'lt', 'lte', 'exists'];

    public const ACTIONS = ['set_state', 'set_lead_status', 'set_custom_field', 'log_note'];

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

        return [
            'entry_step' => $entryStep,
            'max_steps' => max(1, min(30, (int) ($definition['max_steps'] ?? 15))),
            'max_duration_minutes' => max(1, min(43200, (int) ($definition['max_duration_minutes'] ?? 10080))),
            'steps' => $normalizedSteps,
        ];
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
            ],
            'end' => ['type' => 'end'],
        };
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

        return [
            'type' => 'ai_decision',
            'prompt' => mb_substr($prompt, 0, 1000),
            'routes' => $cleanRoutes,
            'fallback_step' => $assertTarget($step['fallback_step'] ?? null, 'fallback_step'),
        ];
    }

    private static function requireString(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("{$field} é obrigatório.");
        }

        return trim($value);
    }
}
