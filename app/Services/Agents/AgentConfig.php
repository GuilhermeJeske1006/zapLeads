<?php

namespace App\Services\Agents;

use InvalidArgumentException;

/**
 * Validates and normalizes an agent's configuration before it is stored. Secrets never belong
 * here. Tools and knowledge bases are only accepted once registered (none are yet).
 */
final class AgentConfig
{
    public const TIERS = ['fast', 'quality'];

    public const IDIOMAS = ['pt_BR', 'es'];

    /** Tools an agent may be given. Empty until the tool executor (phase 4) exists. */
    public const REGISTERED_TOOLS = [];

    private const TEXT_LIMITS = [
        'objetivo' => 500,
        'instrucoes' => 4000,
        'tom' => 300,
    ];

    /**
     * @param list<string>|null $allowedTools Registered tools for this tenant (null defaults to REGISTERED_TOOLS)
     * @param list<int>|null $allowedKnowledgeBaseIds Active knowledge base IDs owned by this tenant (null rejects all)
     * @param list<int>|null $allowedDelegateAgentIds Active delegate agent IDs owned by this tenant (excluding self)
     * @return array{objetivo: string, instrucoes: string, tom: string, idioma: ?string, tier: string,
     *               max_caracteres: int, catalogo: bool, handoff: bool, ferramentas: list<string>,
     *               base_conhecimento_ids: list<int>, delegados_permitidos: list<int>,
     *               limites: array{max_steps: int, max_tool_calls: int, timeout_seconds: int, max_delegations: int, max_delegation_depth: int}}
     *
     * @throws InvalidArgumentException with every problem found
     */
    public static function normalize(
        array $input,
        ?array $allowedTools = null,
        ?array $allowedKnowledgeBaseIds = null,
        ?array $allowedDelegateAgentIds = null,
    ): array {
        $errors = [];

        $unknown = array_diff(array_keys($input), [...array_keys(self::TEXT_LIMITS), 'idioma', 'tier', 'max_caracteres', 'catalogo', 'handoff', 'ferramentas', 'base_conhecimento_ids', 'delegados_permitidos', 'limites']);
        if ($unknown) {
            $errors[] = 'unknown fields: ' . implode(', ', $unknown);
        }

        $text = [];
        foreach (self::TEXT_LIMITS as $field => $limit) {
            $value = $input[$field] ?? '';
            if (!is_string($value)) {
                $errors[] = "{$field} must be text";
                $value = '';
            }
            $value = trim($value);
            if (mb_strlen($value) > $limit) {
                $errors[] = "{$field} is longer than {$limit} characters";
            }
            $text[$field] = $value;
        }
        if ($text['instrucoes'] === '') {
            $errors[] = 'instrucoes is required';
        }

        $idioma = $input['idioma'] ?? null;
        if ($idioma !== null && !in_array($idioma, self::IDIOMAS, true)) {
            $errors[] = 'idioma must be one of ' . implode(', ', self::IDIOMAS);
        }

        $tier = $input['tier'] ?? 'quality';
        if (!in_array($tier, self::TIERS, true)) {
            $errors[] = 'tier must be fast or quality';
        }

        $allowed = $allowedTools ?? self::REGISTERED_TOOLS;
        $ferramentas = $input['ferramentas'] ?? [];
        if (!is_array($ferramentas) || array_diff($ferramentas, $allowed)) {
            $errors[] = 'ferramentas lists tools that are not registered';
        }

        $allowedBases = $allowedKnowledgeBaseIds ?? [];
        $bases = $input['base_conhecimento_ids'] ?? [];
        $cleanBases = [];
        if (!is_array($bases)) {
            $errors[] = 'base_conhecimento_ids must be a list of ids';
        } else {
            foreach ($bases as $baseId) {
                if (!is_int($baseId) || !in_array($baseId, $allowedBases, true)) {
                    $errors[] = 'base_conhecimento_ids lists knowledge bases that are not authorized';
                    break;
                }
                $cleanBases[] = $baseId;
            }
        }

        $allowedDelegates = $allowedDelegateAgentIds ?? [];
        $delegates = $input['delegados_permitidos'] ?? [];
        $cleanDelegates = [];
        if (!is_array($delegates)) {
            $errors[] = 'delegados_permitidos must be a list of ids';
        } else {
            foreach ($delegates as $delegateId) {
                if (!is_int($delegateId) || !in_array($delegateId, $allowedDelegates, true)) {
                    $errors[] = 'delegados_permitidos lists agents that are not authorized';
                    break;
                }
                $cleanDelegates[] = $delegateId;
            }
        }

        if ($errors) {
            throw new InvalidArgumentException(implode('; ', $errors));
        }

        $limites = is_array($input['limites'] ?? null) ? $input['limites'] : [];

        return [
            ...$text,
            'idioma' => $idioma,
            'tier' => $tier,
            'max_caracteres' => self::clamp($input['max_caracteres'] ?? 300, 80, 1000),
            'catalogo' => (bool) ($input['catalogo'] ?? true),
            'handoff' => (bool) ($input['handoff'] ?? true),
            'ferramentas' => array_values($ferramentas),
            'base_conhecimento_ids' => array_values(array_unique($cleanBases)),
            'delegados_permitidos' => array_values(array_unique($cleanDelegates)),
            'limites' => [
                'max_steps' => self::clamp($limites['max_steps'] ?? 1, 1, 8),
                'max_tool_calls' => self::clamp($limites['max_tool_calls'] ?? 0, 0, 5),
                'timeout_seconds' => self::clamp($limites['timeout_seconds'] ?? 60, 5, 120),
                'max_delegations' => self::clamp($limites['max_delegations'] ?? 0, 0, 3),
                'max_delegation_depth' => self::clamp($limites['max_delegation_depth'] ?? 1, 0, 2),
            ],
        ];
    }

    private static function clamp(mixed $value, int $min, int $max): int
    {
        return max($min, min($max, (int) $value));
    }
}
