<?php

namespace App\Services\Admin;

use App\Models\Agent;
use App\Models\AgentVersion;
use App\Models\Empresa;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Services\Agents\AgentService;
use App\Services\Operations\AuditLogger;
use App\Services\Workflows\WorkflowConfig;
use App\Services\Workflows\WorkflowService;
use InvalidArgumentException;

/**
 * AI revisions of an existing workflow or agent for the company editor: a preview to review, then
 * the same draft and publish the studio tabs use. Name and trigger have no draft: they apply at once.
 */
class StudioRevision
{
    private const AGENT_FIELDS = [
        'nome' => ['Nome (vale na hora)', 80],
        'objetivo' => ['Objetivo', 300],
        'tom' => ['Tom', 120],
        'instrucoes' => ['Instruções', 4000],
        'tier' => ['Modelo', null],
        'catalogo' => ['Usa o catálogo', null],
        'handoff' => ['Pode transferir para humano', null],
        'max_caracteres' => ['Máximo de caracteres', null],
    ];

    public function __construct(
        private readonly StudioDraftGenerator $generator,
        private readonly AgentService $agents,
        private readonly WorkflowService $workflows,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{tipo: string, id: int, titulo: string, pedido: string}  $item  from StudioDraftGenerator::plan()
     * @return array<string, mixed>|null null when the AI proposed no change
     *
     * @throws InvalidArgumentException
     */
    public function draft(Empresa $empresa, array $item, string $briefing): ?array
    {
        $request = mb_substr("Altere neste registro: {$item['pedido']}\n\n"
            ."Pedido completo do superadmin (aplique só o que for deste registro): {$briefing}", 0, 4000);

        [$lines, $data, $warning] = $item['tipo'] === 'workflow'
            ? $this->workflow($empresa, $item['id'], $request)
            : $this->agent($empresa, $item['id'], $request);
        if ($lines === []) {
            return null;
        }

        return [
            'tipo' => $item['tipo'],
            'id' => $item['id'],
            'titulo' => $item['titulo'],
            'linhas' => $lines,
            'dados' => $data,
            'aviso' => $warning,
            'base' => $this->fingerprint($empresa, $item['tipo'], $item['id']),
        ];
    }

    /** Changes whenever the record a preview was made from does. */
    public function fingerprint(Empresa $empresa, string $type, int $id): string
    {
        if ($type === 'workflow') {
            $workflow = Workflow::where('empresa_id', $empresa->id)->find($id);
            $version = $workflow ? $this->workflowVersion($workflow) : null;
            $state = [$workflow?->nome, $workflow?->trigger_type, $version?->id, $version?->status, $version?->definition];
        } else {
            $agent = $empresa->agents()->find($id);
            $version = $agent ? $this->agentVersion($agent) : null;
            $state = [$agent?->nome, $version?->id, $version?->status, $version?->config];
        }

        return sha1((string) json_encode($state));
    }

    /**
     * Saves a reviewed draft. Run it inside a transaction.
     *
     * @param  array<string, mixed>  $draft
     *
     * @throws InvalidArgumentException
     */
    public function apply(Empresa $empresa, array $draft, bool $publish, User $actor, ?string $ip = null): void
    {
        $data = $draft['dados'];

        if ($draft['tipo'] === 'workflow') {
            $record = Workflow::where('empresa_id', $empresa->id)->findOrFail($draft['id']);
            if (isset($data['nome']) || isset($data['trigger_type'])) {
                $record->update(array_intersect_key($data, ['nome' => true, 'trigger_type' => true]));
            }
            if (!isset($data['definition'])) {
                return;
            }
            $this->workflows->saveDraft($record, $data['definition']);
            $version = $publish ? $this->workflows->publish($record) : null;
        } else {
            $record = $empresa->agents()->findOrFail($draft['id']);
            if (isset($data['nome'])) {
                $record = $this->agents->rename($record, $data['nome']);
            }
            if (!isset($data['config'])) {
                return;
            }
            $this->agents->saveDraft($record, $data['config']);
            $version = $publish ? $this->agents->publish($record) : null;
        }

        if ($version) {
            $this->audit->record(
                action: "{$draft['tipo']}.version_published",
                actor: $actor,
                empresa: $empresa,
                targetType: $draft['tipo'],
                targetId: $record->id,
                context: ['versao' => $version->versao, 'source' => 'ai'],
                ipAddress: $ip,
            );
        }
    }

    /** @return array{0: list<array<string, string>>, 1: array<string, mixed>, 2: string} */
    private function workflow(Empresa $empresa, int $id, string $request): array
    {
        $workflow = Workflow::where('empresa_id', $empresa->id)->find($id);
        $version = $workflow ? $this->workflowVersion($workflow) : null;
        if (!$version) {
            throw new InvalidArgumentException('O fluxo não existe mais.');
        }

        $draft = $this->generator->generate($empresa, 'workflow', $request, [
            'name' => $workflow->nome,
            'trigger' => $workflow->trigger_type,
            'definition_json' => json_encode($version->definition, JSON_UNESCAPED_UNICODE),
        ]);

        $lines = $data = [];
        if ($draft['name'] !== $workflow->nome) {
            $lines[] = self::line('Nome (vale na hora)', $workflow->nome, $draft['name']);
            $data['nome'] = $draft['name'];
        }
        if ($draft['trigger'] !== $workflow->trigger_type) {
            $lines[] = self::line('Gatilho (vale na hora)', $workflow->trigger_type, $draft['trigger']);
            $data['trigger_type'] = $draft['trigger'];
        }

        $before = WorkflowConfig::normalize($version->definition);
        $after = json_decode($draft['definition_json'], true);
        unset($before['layout']);
        $comparable = array_diff_key($after, ['layout' => true]);
        if ($comparable != $before) {
            $data['definition'] = $after;
            foreach (['entry_step' => 'Passo inicial', 'max_steps' => 'Máximo de passos', 'max_duration_minutes' => 'Duração máxima (min)'] as $key => $label) {
                if ($before[$key] !== $comparable[$key]) {
                    $lines[] = self::line($label, $before[$key], $comparable[$key]);
                }
            }
            foreach (array_keys($before['steps'] + $comparable['steps']) as $stepId) {
                $old = $before['steps'][$stepId] ?? null;
                $new = $comparable['steps'][$stepId] ?? null;
                if ($old != $new) {
                    $lines[] = self::line("Passo {$stepId}", $old, $new);
                }
            }
        }

        return [$lines, $data, $this->pendingWarning($version, $workflow->published_version_id, isset($data['definition']))];
    }

    /** @return array{0: list<array<string, string>>, 1: array<string, mixed>, 2: string} */
    private function agent(Empresa $empresa, int $id, string $request): array
    {
        $agent = $empresa->agents()->find($id);
        $version = $agent ? $this->agentVersion($agent) : null;
        if (!$version) {
            throw new InvalidArgumentException('O agente não existe mais.');
        }

        $config = $version->config;
        $current = [
            'nome' => $agent->nome,
            'tipo' => $agent->tipo,
            'objetivo' => (string) ($config['objetivo'] ?? ''),
            'tom' => (string) ($config['tom'] ?? ''),
            'instrucoes' => (string) ($config['instrucoes'] ?? ''),
            'tier' => (string) ($config['tier'] ?? 'quality'),
            'catalogo' => (bool) ($config['catalogo'] ?? true),
            'handoff' => (bool) ($config['handoff'] ?? true),
            'max_caracteres' => (int) ($config['max_caracteres'] ?? 300),
        ];
        $spec = $this->generator->generate($empresa, 'agent', $request, $current);

        $lines = $changed = [];
        foreach (self::AGENT_FIELDS as $field => [$label, $limit]) {
            // The generator cuts long texts: a cut copy of the current value is not a change.
            $same = $spec[$field] === $current[$field]
                || ($limit !== null && $spec[$field] === trim(mb_substr($current[$field], 0, $limit)));
            if (!$same) {
                $lines[] = self::line($label, $current[$field], $spec[$field]);
                $changed[$field] = $spec[$field];
            }
        }

        $data = array_intersect_key($changed, ['nome' => true]);
        unset($changed['nome']);
        if ($changed !== []) {
            // Only what can still be referenced: a paused tool, base or delegate would make the draft unsaveable.
            $allowed = $this->agents->allowedReferences($agent);
            foreach (['ferramentas' => 'tools', 'base_conhecimento_ids' => 'bases', 'delegados_permitidos' => 'delegates'] as $key => $list) {
                $config[$key] = array_values(array_intersect((array) ($config[$key] ?? []), $allowed[$list]));
            }
            $data['config'] = array_merge($config, $changed);
        }

        return [$lines, $data, $this->pendingWarning($version, $agent->published_version_id, isset($data['config']))];
    }

    /** The version the tabs' editors open: the pending draft, else the live one. */
    private function workflowVersion(Workflow $workflow): ?WorkflowVersion
    {
        return $workflow->versions()->where('status', WorkflowVersion::DRAFT)->latest('versao')->first()
            ?? $workflow->publishedVersion()
            ?? $workflow->versions()->latest('versao')->first();
    }

    private function agentVersion(Agent $agent): ?AgentVersion
    {
        return $agent->versions()->where('status', AgentVersion::DRAFT)->latest('versao')->first()
            ?? $agent->versions()->find($agent->published_version_id)
            ?? $agent->versions()->latest('versao')->first();
    }

    private function pendingWarning(WorkflowVersion|AgentVersion $base, ?int $publishedId, bool $versioned): string
    {
        return $versioned && $publishedId && $base->status === 'draft'
            ? 'Já havia um rascunho não publicado. Publicar leva junto o que estava nele.'
            : '';
    }

    /** @return array{rotulo: string, antes: string, depois: string} */
    private static function line(string $label, mixed $before, mixed $after): array
    {
        $text = fn (mixed $value) => match (true) {
            $value === null || $value === '' => 'Sem valor',
            is_bool($value) => $value ? 'Sim' : 'Não',
            is_array($value) => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            default => (string) $value,
        };

        return ['rotulo' => $label, 'antes' => $text($before), 'depois' => $text($after)];
    }
}
