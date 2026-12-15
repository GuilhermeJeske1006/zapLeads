<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentVersion;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\Tool;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Drafts, publishes and rolls back agent versions. The only writer of agents and agent_versions. */
class AgentService
{
    /** Default instructions of the "atendimento" template: the legacy store assistant's. */
    public const TEMPLATE_ATENDIMENTO = 'Você é um atendente de loja virtual. Seja prestativo, cordial e objetivo.';

    public function create(Empresa $empresa, string $nome, array $config, string $tipo = Agent::TIPO_ATENDIMENTO): Agent
    {
        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 80) {
            throw new InvalidArgumentException('O nome do agente é obrigatório (até 80 caracteres).');
        }
        $config = AgentConfig::normalize(
            $config,
            $this->registeredToolsFor($empresa->id),
            $this->knowledgeBaseIdsFor($empresa->id),
            $this->delegateAgentIdsFor($empresa->id),
        );

        return DB::transaction(function () use ($empresa, $nome, $tipo, $config) {
            $agent = Agent::create(['empresa_id' => $empresa->id, 'nome' => $nome, 'tipo' => $tipo]);
            $agent->versions()->create([
                'empresa_id' => $empresa->id, 'versao' => 1, 'status' => AgentVersion::DRAFT, 'config' => $config,
            ]);

            return $agent;
        });
    }

    /** An "atendimento" agent cloned from what the legacy bot uses today (empresas.ai_persona). */
    public function createFromLegacy(Empresa $empresa): Agent
    {
        $persona = trim((string) $empresa->ai_persona);

        return $this->create($empresa, 'Atendimento', [
            'objetivo' => 'Atender clientes que escrevem no WhatsApp da empresa.',
            'instrucoes' => $persona !== '' ? mb_substr($persona, 0, 4000) : self::TEMPLATE_ATENDIMENTO,
            'max_caracteres' => 200,
        ]);
    }

    public function rename(Agent $agent, string $nome): Agent
    {
        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 80) {
            throw new InvalidArgumentException('O nome do agente é obrigatório (até 80 caracteres).');
        }

        if ($agent->nome !== $nome) {
            $agent->update(['nome' => $nome]);
        }

        return $agent->refresh();
    }

    /** Changes the open draft, or opens a new one after the latest version. */
    public function saveDraft(Agent $agent, array $config): AgentVersion
    {
        $config = AgentConfig::normalize(
            $config,
            $this->registeredToolsFor((int) $agent->empresa_id),
            $this->knowledgeBaseIdsFor((int) $agent->empresa_id),
            $this->delegateAgentIdsFor((int) $agent->empresa_id, (int) $agent->id),
        );

        return DB::transaction(function () use ($agent, $config) {
            $draft = $agent->versions()->where('status', AgentVersion::DRAFT)->lockForUpdate()->latest('versao')->first();
            if ($draft) {
                $draft->update(['config' => $config]);

                return $draft;
            }

            return $agent->versions()->create([
                'empresa_id' => $agent->empresa_id,
                'versao' => (int) $agent->versions()->max('versao') + 1,
                'status' => AgentVersion::DRAFT,
                'config' => $config,
            ]);
        });
    }

    /** The open draft goes live; the version it replaces is archived (still available to roll back to). */
    public function publish(Agent $agent): AgentVersion
    {
        return DB::transaction(function () use ($agent) {
            $draft = $agent->versions()->where('status', AgentVersion::DRAFT)->lockForUpdate()->latest('versao')->first();
            if (!$draft) {
                throw new InvalidArgumentException('Não há rascunho pendente para publicar.');
            }
            // Revalidated: the rules may have changed since the draft was saved.
            AgentConfig::normalize(
                $draft->config,
                $this->registeredToolsFor((int) $agent->empresa_id),
                $this->knowledgeBaseIdsFor((int) $agent->empresa_id),
                $this->delegateAgentIdsFor((int) $agent->empresa_id, (int) $agent->id),
            );

            $this->activate($agent, $draft);

            return $draft->refresh();
        });
    }

    /** Puts an earlier version of this agent live again. */
    public function rollback(Agent $agent, int $versao): AgentVersion
    {
        return DB::transaction(function () use ($agent, $versao) {
            $target = $agent->versions()->where('versao', $versao)
                ->where('empresa_id', $agent->empresa_id)
                ->whereIn('status', [AgentVersion::PUBLISHED, AgentVersion::ARCHIVED])
                ->lockForUpdate()->first();
            if (!$target) {
                throw new InvalidArgumentException("A versão {$versao} nunca foi publicada para este agente.");
            }

            $this->activate($agent, $target);

            return $target->refresh();
        });
    }

    private function activate(Agent $agent, AgentVersion $version): void
    {
        $agent->versions()->where('status', AgentVersion::PUBLISHED)->whereKeyNot($version->id)
            ->update(['status' => AgentVersion::ARCHIVED]);
        $version->update(['status' => AgentVersion::PUBLISHED, 'published_at' => $version->published_at ?? now()]);
        $agent->update(['published_version_id' => $version->id]);
    }

    /** @return list<string> */
    private function registeredToolsFor(int $empresaId): array
    {
        return Tool::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->pluck('name')
            ->values()
            ->all();
    }

    /** @return list<int> */
    private function knowledgeBaseIdsFor(int $empresaId): array
    {
        return KnowledgeBase::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** @return list<int> */
    private function delegateAgentIdsFor(int $empresaId, ?int $excludeAgentId = null): array
    {
        return Agent::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->when($excludeAgentId !== null, fn ($q) => $q->whereKeyNot($excludeAgentId))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
