<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\UsageRecord;
use App\Services\AIService;
use App\Services\Costs\UsageMeter;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\KillSwitchService;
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
 * When either flag is off (the default), or no published prospecting agent exists, or the kill
 * switch / quota blocks execution, or any runtime failure occurs, it falls back seamlessly to
 * legacy AIService::conduzirProspeccao() with zero duplicate sends.
 */
class ProspectingAgentAdapter
{
    public function __construct(
        private readonly AIService $ai,
        private readonly KnowledgeService $knowledge,
    ) {}

    public function enabledFor(?Empresa $empresa): bool
    {
        if (!(bool) config('agents.prospecting_enabled') || !(bool) $empresa?->agent_prospecting_ativo) {
            return false;
        }

        return !app(KillSwitchService::class)->isHalted($empresa, KillSwitchService::SCOPE_AGENT_ENGINE);
    }

    /**
     * @param  array<string, mixed>  $playbook  ReplyPlaybook::for()
     * @return array<string, mixed>|null
     */
    public function conduct(Conversation $conversation, array $playbook, ?int $messageId = null): ?array
    {
        $empresa = $conversation->empresa;
        if (!$this->enabledFor($empresa)) {
            return $this->ai->conduzirProspeccao($conversation, $playbook);
        }

        $agent = app(AgentRouter::class)->agentFor($conversation, Agent::TIPO_PROSPECCAO);

        $version = $agent?->publishedVersion();
        if (!$version) {
            return $this->ai->conduzirProspeccao($conversation, $playbook);
        }

        $quotaCheck = app(UsageLedgerService::class)->checkQuota($empresa, UsageRecord::METRIC_AGENT_RUN);
        if (!$quotaCheck['allowed']) {
            return $this->ai->conduzirProspeccao($conversation, $playbook);
        }

        $correlationId = (string) Str::uuid();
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
            $tracked = app(UsageMeter::class)->trackCost(
                fn () => $this->ai->conduzirProspeccao($conversation, $playbook, $contexto)
            );
            $reply = $tracked['result'];
            $runCostUsd = $tracked['anthropic_usd'];
            $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);

            if ($reply === null) {
                $run->update([
                    'status' => AgentRun::FAILED,
                    'erro' => 'empty_or_rejected_reply',
                    'latencia_ms' => $latencyMs,
                    'custo_usd' => $runCostUsd,
                ]);

                return null;
            }

            $run->update([
                'status' => AgentRun::SUCCEEDED,
                'handoff' => ($reply['etapa'] ?? null) === 'humano',
                'latencia_ms' => $latencyMs,
                'custo_usd' => $runCostUsd,
                'modelo' => (string) config('services.anthropic.models.quality', 'quality'),
            ]);

            app(UsageLedgerService::class)->record(
                empresa: $empresa,
                metric: UsageRecord::METRIC_AGENT_RUN,
                idempotencyKey: "agent-prospect-run:{$run->correlation_id}",
                quantity: 1,
                unitCostUsd: $runCostUsd,
                agentId: $agent->id,
                model: $run->modelo,
                correlationId: $run->correlation_id,
                metadata: ['tipo' => Agent::TIPO_PROSPECCAO, 'versao' => $version->versao],
            );

            return $reply;
        } catch (\Throwable $e) {
            $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $run->update([
                'status' => AgentRun::FAILED,
                'erro' => mb_substr(LogRedactor::redactString($e->getMessage()), 0, 500),
                'latencia_ms' => $latencyMs,
                'custo_usd' => $runCostUsd,
            ]);

            Log::warning('ProspectingAgentAdapter failed; falling back to legacy prospecting flow', [
                'empresa_id' => $empresa->id,
                'agent_id' => $agent->id,
                'correlation_id' => $correlationId,
                'error' => LogRedactor::redactString($e->getMessage()),
            ]);

            return $this->ai->conduzirProspeccao($conversation, $playbook);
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
