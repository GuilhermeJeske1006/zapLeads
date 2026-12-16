<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AgencyProject;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\UsageRecord;
use App\Services\AIService;
use App\Services\Costs\BudgetExceeded;
use App\Services\Costs\UsageMeter;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\UsageLedgerService;
use App\Services\Tools\LogRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Optional adapter that routes prospecting replies (ReplyPlaybook conversations) through a
 * tenant's published "prospeccao" Agent version, gated by a dedicated double feature flag:
 *   1. config('agents.prospecting_enabled') === true (AGENT_PROSPECTING_ENABLED)
 *   2. $empresa->agent_prospecting_ativo === true
 *
 * Tenants that have not enabled the adapter can use the legacy playbook while policy allows.
 */
class ProspectingAgentAdapter
{
    public function __construct(
        private readonly AIService $ai,
        private readonly KnowledgeService $knowledge,
        private readonly ReplyExecutionPolicy $policy,
    ) {}

    public function enabledFor(?Empresa $empresa): bool
    {
        if (!(bool) config('agents.prospecting_enabled') || !(bool) $empresa?->agent_prospecting_ativo) {
            return false;
        }

        return $this->policy->haltReason($empresa) === null;
    }

    /**
     * @param  array<string, mixed>  $playbook  ReplyPlaybook::for()
     * @return array<string, mixed>|null
     */
    public function conduct(Conversation $conversation, array $playbook, ?int $messageId = null): ?array
    {
        try {
            return app(UsageMeter::class)->within(
                ['propagate_budget_denial' => true],
                fn () => $this->conductWithBudget($conversation, $playbook, $messageId),
            );
        } catch (BudgetExceeded $e) {
            $this->policy->auditBlock($conversation, $e->reason);
            throw $e;
        }
    }

    private function conductWithBudget(Conversation $conversation, array $playbook, ?int $messageId): ?array
    {
        $empresa = $conversation->empresa;
        if ($reason = $this->policy->blockedReason($empresa, UsageRecord::METRIC_AGENT_RUN)) {
            $this->policy->auditBlock($conversation, $reason);

            return null;
        }

        if (!$this->enabledFor($empresa)) {
            if ($reason = $this->policy->haltReason($empresa)) {
                $this->policy->auditBlock($conversation, $reason);

                return null;
            }

            if ($conversation->whatsappChannel?->agent_id) {
                $this->policy->auditBlock($conversation, 'channel_agent_required');

                return null;
            }

            if (AgencyProject::where('empresa_id', $empresa->id)->where('status', AgencyProject::PILOT)->exists()) {
                $this->policy->auditBlock($conversation, 'pilot_legacy_disabled');

                return null;
            }

            $tracked = app(UsageMeter::class)->trackCost(fn () => $this->ai->conduzirProspeccao($conversation, $playbook));
            if ($tracked['anthropic_usd'] > 0) {
                app(UsageLedgerService::class)->record($empresa, 'legacy_reply:'.Str::uuid(),
                    UsageRecord::METRIC_LEGACY_REPLY, unitCostUsd: $tracked['anthropic_usd'], metadata: ['tipo' => Agent::TIPO_PROSPECCAO]);
            }

            return $tracked['result'];
        }

        $agent = app(AgentRouter::class)->agentFor($conversation, Agent::TIPO_PROSPECCAO);

        $version = $agent?->publishedVersion();
        if (!$version) {
            $this->policy->auditBlock($conversation, 'prospecting_agent_unavailable');

            return null;
        }

        $correlationId = (string) Str::uuid();
        $ledger = app(UsageLedgerService::class);
        $reservation = $ledger->reserveAgentRun($empresa, "agent-prospect-run:{$correlationId}", $agent->id, $correlationId);
        if (!$reservation) {
            $this->policy->auditBlock($conversation,
                $this->policy->blockedReason($empresa, UsageRecord::METRIC_AGENT_RUN) ?? 'monthly_quota_denied');

            return null;
        }

        $run = AgentRun::create([
            'empresa_id' => $empresa->id,
            'agent_id' => $agent->id,
            'agent_version_id' => $version->id,
            'conversation_id' => $conversation->id,
            'message_id' => $messageId,
            'correlation_id' => $correlationId,
            'root_correlation_id' => $correlationId,
            'depth' => 0,
            'status' => AgentRun::RUNNING,
        ]);

        $started = hrtime(true);
        $runCostUsd = 0.0;

        try {
            $contexto = $this->buildAdditionalContext($empresa, $conversation, (array) $version->config);
            $tracked = app(UsageMeter::class)->trackCost(function () use ($conversation, $playbook, $contexto) {
                try {
                    return $this->ai->conduzirProspeccao($conversation, $playbook, $contexto);
                } catch (\Throwable $e) {
                    return $e;
                }
            });
            $reply = $tracked['result'];
            $runCostUsd = $tracked['anthropic_usd'];
            if ($reply instanceof \Throwable) {
                throw $reply;
            }
            $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);

            if ($reply === null) {
                $run->update([
                    'status' => AgentRun::FAILED,
                    'erro' => 'empty_or_rejected_reply',
                    'latencia_ms' => $latencyMs,
                    'custo_usd' => $runCostUsd,
                ]);
                $ledger->settleAgentRun($reservation, $runCostUsd, null, ['status' => AgentRun::FAILED]);

                return null;
            }

            $run->update([
                'status' => AgentRun::SUCCEEDED,
                'handoff' => ($reply['etapa'] ?? null) === 'humano',
                'latencia_ms' => $latencyMs,
                'custo_usd' => $runCostUsd,
                'modelo' => (string) config('services.anthropic.models.quality', 'quality'),
            ]);

            $ledger->settleAgentRun($reservation, $runCostUsd, $run->modelo, [
                'status' => AgentRun::SUCCEEDED, 'tipo' => Agent::TIPO_PROSPECCAO, 'versao' => $version->versao,
            ]);

            return $reply;
        } catch (\Throwable $e) {
            $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $run->update([
                'status' => AgentRun::FAILED,
                'erro' => $e instanceof BudgetExceeded ? $e->reason : mb_substr(LogRedactor::redactString($e->getMessage()), 0, 500),
                'latencia_ms' => $latencyMs,
                'custo_usd' => $runCostUsd,
            ]);

            $ledger->settleAgentRun($reservation, $runCostUsd, null, ['status' => AgentRun::FAILED], $e instanceof BudgetExceeded);
            if ($e instanceof BudgetExceeded) {
                throw $e;
            }

            Log::warning('Prospecting agent run failed', [
                'empresa_id' => $empresa->id,
                'agent_id' => $agent->id,
                'correlation_id' => $correlationId,
                'error' => LogRedactor::redactString($e->getMessage()),
            ]);

            return null;
        }
    }

    /**
     * Builds optional non-overriding guidance and pre-filtered untrusted knowledge context
     * from the published prospecting agent version.
     *
     * @param  array<string, mixed>  $cfg
     */
    private function buildAdditionalContext(Empresa $empresa, Conversation $conversation, array $cfg): string
    {
        $parts = [];

        $objetivo = trim((string) ($cfg['objetivo'] ?? ''));
        $instrucoes = trim((string) ($cfg['instrucoes'] ?? ''));
        $tom = trim((string) ($cfg['tom'] ?? ''));

        if ($objetivo !== '' || $instrucoes !== '' || $tom !== '') {
            $lines = ['Diretrizes da versão publicada do agente de prospecção (não alteram regras de segurança, opt-out, agenda ou veracidade):'];
            if ($objetivo !== '') {
                $lines[] = "Objetivo: {$objetivo}";
            }
            if ($tom !== '') {
                $lines[] = "Tom: {$tom}";
            }
            if ($instrucoes !== '') {
                $lines[] = "Instruções: {$instrucoes}";
            }
            $parts[] = implode("\n", $lines);
        }

        $kbIds = array_values(array_filter(array_map('intval', (array) ($cfg['base_conhecimento_ids'] ?? []))));
        if ($kbIds !== []) {
            $recentLeadQuery = $conversation->messages()
                ->where('sender', 'lead')
                ->where('status', '!=', 'failed')
                ->latest('id')
                ->limit(3)
                ->pluck('message')
                ->reverse()
                ->filter(fn ($m) => is_string($m) && trim($m) !== '')
                ->implode(' ');

            if (trim($recentLeadQuery) !== '') {
                $hits = $this->knowledge->search($empresa, $recentLeadQuery, $kbIds, 3);
                $formatted = $this->knowledge->formatUntrustedContext($hits);
                if ($formatted !== '') {
                    $parts[] = $formatted;
                }
            }
        }

        return implode("\n\n", $parts);
    }
}
