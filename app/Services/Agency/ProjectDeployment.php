<?php

namespace App\Services\Agency;

use App\Models\AgencyProject;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AgentVersion;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\Message;
use App\Models\User;
use App\Services\Autopilot\OperationHealth;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProjectDeployment
{
    public function start(Empresa $empresa, User $actor, ?string $template = null, bool $domainRequired = false): AgencyProject
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($empresa, $actor, $template, $domainRequired) {
            $tenant = Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            if ($project = AgencyProject::where('empresa_id', $tenant->id)->first()) {
                return $project;
            }
            if ($tenant->bot_ativo || $tenant->agent_engine_ativo || $tenant->piloto_ativo) {
                $this->fail('Pause a automação da empresa antes de abrir um projeto.');
            }

            $project = AgencyProject::create([
                'empresa_id' => $tenant->id,
                'status' => AgencyProject::DRAFT,
                'template_slug' => $template,
                'domain_required' => $domainRequired,
            ]);
            $this->audit($project, $actor, null);

            return $project;
        });
    }

    public function advance(
        Empresa $empresa,
        User $actor,
        string $expectedStatus,
        ?int $testedVersion = null,
        ?string $fingerprint = null,
        ?int $channelId = null,
        ?string $phone = null,
        bool $operationalChecks = false,
    ): void {
        $this->authorize($actor);

        DB::transaction(function () use ($empresa, $actor, $expectedStatus, $testedVersion, $fingerprint, $channelId, $phone, $operationalChecks) {
            $tenant = Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $project = AgencyProject::where('empresa_id', $tenant->id)->lockForUpdate()->firstOrFail();
            if ($project->status !== $expectedStatus) {
                $this->fail('O projeto mudou. Atualize o painel e tente novamente.');
            }

            $changes = match ($project->status) {
                AgencyProject::DRAFT => ['status' => AgencyProject::REVIEW],
                AgencyProject::REVIEW => $this->acceptSimulation($tenant, $testedVersion, $fingerprint),
                AgencyProject::TESTED => $this->approveReadiness($project),
                AgencyProject::READY => $this->startPilot($project, $channelId, $phone, $operationalChecks),
                AgencyProject::PILOT => $this->activate($project, $operationalChecks),
                default => $this->fail('O projeto já está ativo.'),
            };

            $project->update($changes);
            if ($project->status === AgencyProject::PILOT) {
                $tenant->update(['bot_ativo' => true, 'agent_engine_ativo' => true]);
            }
            $this->audit($project, $actor, $expectedStatus);
        });
    }

    public function resetToReview(Empresa $empresa, User $actor): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($empresa, $actor) {
            $tenant = Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $project = AgencyProject::where('empresa_id', $tenant->id)->lockForUpdate()->firstOrFail();
            $previous = $project->status;

            $tenant->update([
                'bot_ativo' => false, 'agent_engine_ativo' => false, 'piloto_ativo' => false,
                'prospeccao_envio_automatico' => false, 'indicacao_envio_automatico' => false,
            ]);
            $project->update([
                'status' => AgencyProject::REVIEW,
                'tested_version_id' => null, 'tested_configuration' => null, 'tested_at' => null,
                'pilot_channel_id' => null, 'pilot_contact_hash' => null, 'pilot_started_at' => null, 'activated_at' => null,
            ]);
            $this->audit($project, $actor, $previous);
        });
    }

    public function hasProject(Empresa $empresa): bool
    {
        return AgencyProject::where('empresa_id', $empresa->id)->exists();
    }

    public function permitsAutomation(?Empresa $empresa, string $scope, bool $activating = false): bool
    {
        return $empresa !== null
            && ($activating || !Empresa::whereKey($empresa->id)->whereNotNull('operacao_pausada_at')->exists())
            && !app(KillSwitchService::class)->isHalted($empresa, $scope)
            // The existing release approves inbound atendimento only.
            && !$this->hasProject($empresa);
    }

    public function permitsReply(Conversation $conversation, ?int $messageId = null): bool
    {
        $empresa = $conversation->empresa;
        if (!$empresa || $empresa->operacao_pausada_at || app(KillSwitchService::class)->isHalted($empresa)) {
            return false;
        }

        $project = AgencyProject::where('empresa_id', $conversation->empresa_id)->first();
        if (!$project) {
            return true;
        }

        if (!in_array($project->status, [AgencyProject::PILOT, AgencyProject::ACTIVE], true)
            || !config('agents.engine_enabled') || !$empresa->agent_engine_ativo
            || $project->pilot_channel_id === null || $project->pilot_started_at === null
            || (int) $project->pilot_channel_id !== (int) $conversation->whatsapp_channel_id
            || !$this->channelReady($project, $project->pilot_channel_id) || !$this->versionReady($project)) {
            return false;
        }

        $channel = $conversation->whatsappChannel;
        if ($channel?->agent_id && (int) $channel->agent?->published_version_id !== (int) $project->tested_version_id) {
            return false;
        }
        if ($project->status === AgencyProject::PILOT
            && !hash_equals((string) $project->pilot_contact_hash, $this->contactHash($conversation->telefone_e164 ?? $conversation->telefone))) {
            return false;
        }

        return $messageId !== null && $conversation->messages()->whereKey($messageId)->where('sender', 'lead')
            ->where('created_at', '>=', $project->pilot_started_at)->exists();
    }

    public function fingerprint(AgentVersion $version): string
    {
        return hash('sha256', json_encode($version->config, JSON_THROW_ON_ERROR));
    }

    public function checklist(AgencyProject $project): array
    {
        $tenant = $project->empresa;
        $config = $this->testedVersion($project)?->config ?? [];
        $bases = array_unique(array_map('intval', $config['base_conhecimento_ids'] ?? []));
        $basesReady = KnowledgeBase::where('empresa_id', $tenant->id)->where('ativo', true)
            ->whereIn('id', $bases)->whereHas('documents')->count() === count($bases);
        $domains = $tenant->domains()->where('status', '!=', \App\Models\Domain::STATUS_DISABLED)->get();

        return [
            'Versão de atendimento aprovada e publicada' => $this->versionReady($project),
            'Bases vinculadas com conteúdo' => $basesReady,
            'Domínio com DNS e TLS verificados, quando configurado' => (!$project->domain_required || $domains->isNotEmpty())
                && $domains->every(fn ($domain) => $domain->isActive()),
            'Fluxos ativos publicados' => !$tenant->workflows()->where('ativo', true)->whereNull('published_version_id')->exists(),
            'Integrações ativas testadas' => !$tenant->integrations()->where('ativo', true)
                ->where(fn ($query) => $query->whereNull('last_test_ok')->orWhere('last_test_ok', false))->exists(),
        ];
    }

    private function acceptSimulation(Empresa $tenant, ?int $versionId, ?string $fingerprint): array
    {
        $version = AgentVersion::where('empresa_id', $tenant->id)->whereKey($versionId)
            ->whereHas('agent', fn ($query) => $query->where('empresa_id', $tenant->id)->where('tipo', Agent::TIPO_ATENDIMENTO))->first();
        if (!$version || !$fingerprint || $this->fingerprint($version) !== $fingerprint) {
            $this->fail('Execute uma simulação aprovada para a versão atual do agente.');
        }

        return [
            'status' => AgencyProject::TESTED,
            'tested_version_id' => $version->id,
            'tested_configuration' => $fingerprint,
            'tested_at' => now(),
        ];
    }

    private function approveReadiness(AgencyProject $project): array
    {
        $this->assertReady($project);

        return ['status' => AgencyProject::READY];
    }

    private function startPilot(AgencyProject $project, ?int $channelId, ?string $phone, bool $operationalChecks): array
    {
        $this->assertReady($project);
        $this->assertRuntimeReady($project, $channelId, $operationalChecks);
        $canonical = Phone::normalize($phone, $project->empresa->country ?: 'BR');
        if (!$canonical) {
            $this->fail('Informe um número de teste válido.');
        }

        return [
            'status' => AgencyProject::PILOT,
            'pilot_channel_id' => $channelId,
            'pilot_contact_hash' => $this->contactHash($canonical),
            'pilot_started_at' => now(),
        ];
    }

    private function activate(AgencyProject $project, bool $operationalChecks): array
    {
        $this->assertReady($project);
        $this->assertRuntimeReady($project, $project->pilot_channel_id, $operationalChecks);
        if (!$project->empresa->bot_ativo || !$project->empresa->agent_engine_ativo) {
            $this->fail('O atendimento do piloto está pausado.');
        }

        $delivered = Message::where('ai_generated', true)->where('automation_purpose', 'reply')
            ->whereNotNull('reply_to_message_id')->whereIn('status', ['delivered', 'read'])
            ->where('created_at', '>=', $project->pilot_started_at)
            ->whereHas('conversation', fn ($query) => $query->where('empresa_id', $project->empresa_id)
                ->where('whatsapp_channel_id', $project->pilot_channel_id))
            ->with('conversation')->lazyById();
        foreach ($delivered as $message) {
            $phone = $message->conversation->telefone_e164 ?? $message->conversation->telefone;
            if (hash_equals((string) $project->pilot_contact_hash, $this->contactHash($phone))
                && AgentRun::where('empresa_id', $project->empresa_id)
                    ->where('agent_version_id', $project->tested_version_id)
                    ->where('conversation_id', $message->conversation_id)
                    ->where('message_id', $message->reply_to_message_id)
                    ->where('created_at', '>=', $project->pilot_started_at)
                    ->where('status', AgentRun::SUCCEEDED)->exists()) {
                return ['status' => AgencyProject::ACTIVE, 'activated_at' => now()];
            }
        }

        $this->fail('Aguarde a confirmação de entrega de uma resposta no contato de teste.');
    }

    private function assertReady(AgencyProject $project): void
    {
        $pending = array_keys(array_filter($this->checklist($project), fn ($ready) => !$ready));
        if ($pending !== []) {
            $this->fail('Pendências: ' . implode('; ', $pending) . '.');
        }
    }

    private function assertRuntimeReady(AgencyProject $project, ?int $channelId, bool $operationalChecks): void
    {
        if (!$operationalChecks || !$this->channelReady($project, $channelId)) {
            $this->fail('Confirme o checklist operacional e selecione um canal verificado da empresa.');
        }
        if (!config('agents.engine_enabled') || app(KillSwitchService::class)->isHalted($project->empresa)
            || !app(OperationHealth::class)->report()['healthy']) {
            $this->fail('Confirme o motor de agentes, scheduler, workers e autoteste operacional.');
        }
    }

    private function channelReady(AgencyProject $project, ?int $channelId): bool
    {
        $channel = $project->empresa->whatsappChannels()->sendable()->find($channelId);

        return $channel && $channel->status === 'ready' && $channel->sender_status !== 'OFFLINE';
    }

    private function versionReady(AgencyProject $project): bool
    {
        $version = $this->testedVersion($project);
        if (!$version || $this->fingerprint($version) !== $project->tested_configuration
            || $version->status !== AgentVersion::PUBLISHED) {
            return false;
        }

        $liveVersions = $project->empresa->agents()->where('tipo', Agent::TIPO_ATENDIMENTO)
            ->where('ativo', true)->whereNotNull('published_version_id')->pluck('published_version_id');

        return $liveVersions->count() === 1 && (int) $liveVersions->first() === $version->id;
    }

    private function testedVersion(AgencyProject $project): ?AgentVersion
    {
        return AgentVersion::where('empresa_id', $project->empresa_id)->find($project->tested_version_id);
    }

    private function contactHash(?string $phone): string
    {
        return hash_hmac('sha256', (string) $phone, (string) config('app.key'));
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->isMasterAdmin(), 403);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['deployment' => $message]);
    }

    private function audit(AgencyProject $project, User $actor, ?string $previous): void
    {
        app(AuditLogger::class)->record('agency.project_transition', actor: $actor, empresa: $project->empresa,
            targetType: 'agency_project', targetId: $project->id, context: [
                'from' => $previous, 'to' => $project->status, 'agent_version_id' => $project->tested_version_id,
                'pilot_channel_id' => $project->pilot_channel_id,
            ]);
    }
}
