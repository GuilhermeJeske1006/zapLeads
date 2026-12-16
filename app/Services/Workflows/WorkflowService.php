<?php

namespace App\Services\Workflows;

use App\Models\Agent;
use App\Models\Empresa;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Models\WorkflowVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Manages versioned workflow drafts, immutable publishing and rollback. */
class WorkflowService
{
    public function create(Empresa $empresa, string $nome, array $definition, string $triggerType = 'message.received', ?string $slug = null): Workflow
    {
        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 100) {
            throw new InvalidArgumentException('nome do workflow é obrigatório (até 100 caracteres).');
        }
        if (!in_array($triggerType, Workflow::TRIGGERS, true)) {
            throw new InvalidArgumentException("trigger_type inválido: {$triggerType}");
        }
        $cleanSlug = Str::slug($slug ?: $nome);
        if ($cleanSlug === '') {
            throw new InvalidArgumentException('slug do workflow inválido.');
        }

        $normalized = WorkflowConfig::normalize($definition);
        $this->validateDecisionAgents($empresa->id, $normalized);

        return DB::transaction(function () use ($empresa, $nome, $cleanSlug, $triggerType, $normalized) {
            $workflow = Workflow::create([
                'empresa_id' => $empresa->id,
                'nome' => $nome,
                'slug' => $cleanSlug,
                'trigger_type' => $triggerType,
                'ativo' => true,
            ]);
            $workflow->versions()->create([
                'empresa_id' => $empresa->id,
                'versao' => 1,
                'status' => WorkflowVersion::DRAFT,
                'definition' => $normalized,
            ]);

            return $workflow;
        });
    }

    public function saveDraft(Workflow $workflow, array $definition): WorkflowVersion
    {
        $normalized = WorkflowConfig::normalize($definition);
        $this->validateDecisionAgents($workflow->empresa_id, $normalized);

        return DB::transaction(function () use ($workflow, $normalized) {
            $draft = $workflow->versions()->where('status', WorkflowVersion::DRAFT)->lockForUpdate()->latest('versao')->first();
            if ($draft) {
                $draft->update(['definition' => $normalized]);

                return $draft;
            }

            return $workflow->versions()->create([
                'empresa_id' => $workflow->empresa_id,
                'versao' => (int) $workflow->versions()->max('versao') + 1,
                'status' => WorkflowVersion::DRAFT,
                'definition' => $normalized,
            ]);
        });
    }

    public function publish(Workflow $workflow): WorkflowVersion
    {
        return DB::transaction(function () use ($workflow) {
            $draft = $workflow->versions()->where('status', WorkflowVersion::DRAFT)->lockForUpdate()->latest('versao')->first();
            if (!$draft) {
                throw new InvalidArgumentException('Não há rascunho de workflow para publicar.');
            }
            WorkflowConfig::normalize($draft->definition);

            $workflow->versions()->where('status', WorkflowVersion::PUBLISHED)->whereKeyNot($draft->id)
                ->update(['status' => WorkflowVersion::ARCHIVED]);
            $draft->update(['status' => WorkflowVersion::PUBLISHED, 'published_at' => now()]);
            $workflow->update(['published_version_id' => $draft->id]);

            return $draft->refresh();
        });
    }

    public function rollback(Workflow $workflow, int $versao): WorkflowVersion
    {
        return DB::transaction(function () use ($workflow, $versao) {
            $target = $workflow->versions()
                ->where('versao', $versao)
                ->where('empresa_id', $workflow->empresa_id)
                ->whereIn('status', [WorkflowVersion::PUBLISHED, WorkflowVersion::ARCHIVED])
                ->lockForUpdate()
                ->first();

            if (!$target) {
                throw new InvalidArgumentException("Versão {$versao} não encontrada para rollback.");
            }

            $workflow->versions()->where('status', WorkflowVersion::PUBLISHED)->whereKeyNot($target->id)
                ->update(['status' => WorkflowVersion::ARCHIVED]);
            $target->update(['status' => WorkflowVersion::PUBLISHED, 'published_at' => $target->published_at ?? now()]);
            $workflow->update(['published_version_id' => $target->id]);

            return $target->refresh();
        });
    }

    /** Deletes a paused workflow with no run still going (its finished runs go with it). */
    public function delete(Workflow $workflow): void
    {
        if ($workflow->ativo) {
            throw new InvalidArgumentException("Pause o workflow '{$workflow->nome}' antes de excluí-lo.");
        }
        $open = WorkflowRun::where('empresa_id', $workflow->empresa_id)->where('workflow_id', $workflow->id)
            ->whereIn('status', [WorkflowRun::STATUS_RUNNING, WorkflowRun::STATUS_WAITING, WorkflowRun::STATUS_WAITING_APPROVAL, WorkflowRun::STATUS_WAITING_HUMAN])
            ->count();
        if ($open > 0) {
            throw new InvalidArgumentException("O workflow tem {$open} execução(ões) em andamento. Cancele-as antes de excluir.");
        }

        DB::transaction(function () use ($workflow) {
            $workflow->update(['published_version_id' => null]);
            $workflow->delete();
        });
    }

    private function validateDecisionAgents(int $empresaId, array $definition): void
    {
        $ids = collect($definition['steps'])->where('type', 'ai_decision')->pluck('agent_id')->filter()->unique();
        if ($ids->isNotEmpty() && Agent::where('empresa_id', $empresaId)->whereIn('id', $ids)->count() !== $ids->count()) {
            throw new InvalidArgumentException('Selecione agentes cadastrados nesta empresa.');
        }
    }
}
