<?php

namespace App\Services\Admin;

use App\Models\Agent;
use App\Services\Workflows\WorkflowConfig;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use TypeError;

final class BriefingProjectPlan
{
    public const TRIGGERS = ['message.received', 'lead.created', 'manual'];

    private function __construct(
        public readonly array $agents,
        public readonly array $workflows,
        public readonly array $notes,
    ) {}

    public static function from(array $plan): self
    {
        $agents = array_values((array) ($plan['additional_agents'] ?? []));
        $keys = empty($plan['agent']) ? [] : ['principal' => true];
        $prospecting = false;
        if (count($agents) > 4) {
            throw new InvalidArgumentException('A prévia aceita até quatro agentes adicionais.');
        }

        foreach ($agents as $agent) {
            $key = $agent['key'] ?? '';
            $type = $agent['tipo'] ?? '';
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $key) || $key === 'principal' || isset($keys[$key])) {
                throw new InvalidArgumentException('Cada agente precisa de um identificador único no plano.');
            }
            if (!in_array($type, [Agent::TIPO_ESPECIALISTA, Agent::TIPO_PROSPECCAO], true)
                || ($type === Agent::TIPO_PROSPECCAO && $prospecting)) {
                throw new InvalidArgumentException('Use perfis especialistas e até um agente de prospecção.');
            }
            $keys[$key] = true;
            $prospecting = $prospecting || $type === Agent::TIPO_PROSPECCAO;
        }

        foreach (array_merge(isset($plan['agent']) ? [$plan['agent']] : [], $agents) as $agent) {
            if (!is_string($agent['nome'] ?? null) || trim($agent['nome']) === ''
                || !is_string($agent['instrucoes'] ?? null) || trim($agent['instrucoes']) === '') {
                throw new InvalidArgumentException('Preencha o nome e as instruções de cada agente.');
            }
            if (!is_string($agent['objetivo'] ?? '') || !is_string($agent['tom'] ?? '')) {
                throw new InvalidArgumentException('Use texto no objetivo e no tom de voz de cada agente.');
            }
        }

        $workflows = array_values((array) ($plan['workflows'] ?? []));
        if (count($workflows) > 4) {
            throw new InvalidArgumentException('A prévia aceita até quatro fluxos.');
        }
        $slugs = [];
        foreach ($workflows as $index => $flow) {
            if (!is_string($flow['nome'] ?? null) || !is_string($flow['objetivo'] ?? '')) {
                throw new InvalidArgumentException('Use texto no nome e no objetivo de cada fluxo.');
            }
            $name = mb_substr(trim($flow['nome']), 0, 100);
            $slug = Str::slug($name);
            $trigger = $flow['trigger_type'] ?? '';
            if ($slug === '' || isset($slugs[$slug])) {
                throw new InvalidArgumentException('Cada fluxo precisa de um nome único no plano.');
            }
            $slugs[$slug] = true;
            if (!in_array($trigger, self::TRIGGERS, true)) {
                throw new InvalidArgumentException("Gatilho inválido no fluxo «{$name}».");
            }
            try {
                $definition = self::workflowDefinition($flow['definition_json'] ?? '', $keys);
            } catch (InvalidArgumentException|JsonException|TypeError $exception) {
                throw new InvalidArgumentException("Revise o fluxo «{$name}». " . $exception->getMessage(), previous: $exception);
            }
            $workflows[$index] = [
                'nome' => $name,
                'objetivo' => mb_substr(trim($flow['objetivo'] ?? ''), 0, 1000),
                'trigger_type' => $trigger,
                'definition' => $definition,
            ];
        }

        return new self($agents, $workflows, [
            'suggestions' => self::notes($plan['suggestions'] ?? [], ['titulo' => 120, 'uso' => 600, 'requisitos' => 400]),
            'test_scenarios' => self::notes($plan['test_scenarios'] ?? [], ['mensagem' => 400, 'resultado' => 600]),
        ]);
    }

    private static function workflowDefinition(string $json, array $agentKeys): array
    {
        $definition = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($definition) || !is_array($definition['steps'] ?? null) || count($definition['steps']) > 10) {
            throw new InvalidArgumentException('Informe a definição JSON com até dez passos.');
        }
        $bindings = [];
        foreach ($definition['steps'] as $id => $step) {
            if (($step['type'] ?? null) === 'tool') {
                throw new InvalidArgumentException("Configure a integração antes de incluir uma ferramenta no passo {$id}.");
            }
            if (($step['type'] ?? null) === 'action' && !in_array($step['action'] ?? null, ['log_note', 'notify_team', 'set_state'], true)) {
                throw new InvalidArgumentException("Ação indisponível nesta prévia no passo {$id}.");
            }
            if (($step['type'] ?? null) !== 'ai_decision') {
                continue;
            }
            $key = $step['agent_key'] ?? null;
            if (!is_string($key) || !isset($agentKeys[$key]) || array_key_exists('agent_id', $step)) {
                throw new InvalidArgumentException("Selecione um agente deste projeto por agent_key no passo {$id}.");
            }
            $bindings[$id] = $key;
        }

        $definition = WorkflowConfig::normalize($definition);
        foreach ($bindings as $id => $key) {
            $definition['steps'][$id]['agent_key'] = $key;
        }

        self::assertTerminatingPaths($definition['entry_step'], $definition['steps']);

        return $definition;
    }

    private static function assertTerminatingPaths(string $id, array $steps, array $path = []): void
    {
        if (isset($path[$id])) {
            throw new InvalidArgumentException("O fluxo volta ao passo {$id} sem terminar.");
        }
        $path[$id] = true;
        $step = $steps[$id];
        $destinations = match ($step['type']) {
            'condition' => [$step['then'], $step['else']],
            'ai_decision' => [...array_values($step['routes']), $step['fallback_step']],
            'end', 'handoff' => [],
            default => [$step['next']],
        };
        foreach (array_unique($destinations) as $target) {
            self::assertTerminatingPaths($target, $steps, $path);
        }
    }

    private static function notes(mixed $items, array $fields): array
    {
        $notes = [];
        foreach (array_slice((array) $items, 0, 6) as $item) {
            $entry = [];
            foreach ($fields as $key => $limit) {
                $value = $item[$key] ?? '';
                $entry[$key] = is_string($value) ? mb_substr(trim($value), 0, $limit) : '';
            }
            if (!in_array('', $entry, true)) {
                $notes[] = $entry;
            }
        }

        return $notes;
    }
}
