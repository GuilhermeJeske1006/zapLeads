<?php

namespace App\Services\Operations;

use App\Models\AgentDelegation;
use App\Models\AgentRun;
use App\Models\ApiUsage;
use App\Models\AutomationIncident;
use App\Models\Empresa;
use App\Models\ToolRun;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Services\Autopilot\OperationHealth;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operational observability: latency, success rate, consumption by tenant/agent/model,
 * queue health, failed-job recovery, kill switch states, and alerts.
 */
class ObservabilityService
{
    public function __construct(
        private readonly KillSwitchService $killSwitch,
        private readonly UsageLedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Computes observability snapshot scoped to optional empresa IDs (null = platform-wide).
     *
     * @param list<int>|null $empresaIds
     * @return array<string, mixed>
     */
    public function metrics(?array $empresaIds = null, int $days = 30): array
    {
        $since = now()->subDays(max(1, min(90, $days)));

        $runsQuery = AgentRun::where('created_at', '>=', $since);
        $delegationsQuery = AgentDelegation::where('created_at', '>=', $since);
        $toolRunsQuery = ToolRun::where('created_at', '>=', $since);
        $workflowRunsQuery = WorkflowRun::where('created_at', '>=', $since);
        $apiUsageQuery = ApiUsage::where('created_at', '>=', $since);
        $incidentsQuery = AutomationIncident::whereNull('resolved_at');

        if ($empresaIds !== null) {
            $runsQuery->whereIn('empresa_id', $empresaIds);
            $delegationsQuery->whereIn('empresa_id', $empresaIds);
            $toolRunsQuery->whereIn('empresa_id', $empresaIds);
            $workflowRunsQuery->whereIn('empresa_id', $empresaIds);
            $apiUsageQuery->whereIn('empresa_id', $empresaIds);
            $incidentsQuery->whereIn('empresa_id', $empresaIds);
        }

        $runs = $runsQuery->get(['empresa_id', 'agent_id', 'status', 'modelo', 'latencia_ms', 'custo_usd', 'handoff']);
        $totalRuns = $runs->count();
        $succeededRuns = $runs->where('status', 'succeeded')->count();
        $failedRuns = $runs->whereIn('status', ['failed', 'fallback'])->count();
        $latencies = $runs->pluck('latencia_ms')->filter(fn ($v) => $v !== null)->sort()->values();
        $avgLatency = $latencies->isNotEmpty() ? (int) round($latencies->avg()) : 0;
        $p95Latency = $latencies->isNotEmpty()
            ? (int) $latencies[(int) min($latencies->count() - 1, floor($latencies->count() * 0.95))]
            : 0;
        $successRate = $totalRuns > 0 ? round(($succeededRuns / $totalRuns) * 100, 2) : 100.0;

        $byAgent = $runs->groupBy('agent_id')->map(fn ($group, $agentId) => [
            'agent_id' => $agentId ? (int) $agentId : null,
            'runs' => $group->count(),
            'succeeded' => $group->where('status', 'succeeded')->count(),
            'avg_latency_ms' => (int) round($group->pluck('latencia_ms')->filter(fn ($v) => $v !== null)->avg() ?? 0),
            'cost_usd' => round((float) $group->sum('custo_usd'), 6),
        ])->values()->all();

        $byModel = $runs->groupBy(fn ($r) => $r->modelo ?: 'unknown')->map(fn ($group, $model) => [
            'model' => (string) $model,
            'runs' => $group->count(),
            'cost_usd' => round((float) $group->sum('custo_usd'), 6),
        ])->values()->all();

        $delegations = $delegationsQuery->get(['status']);
        $delegationsBlocked = $delegations->filter(fn ($d) => str_starts_with((string) $d->status, 'blocked_'))->count();

        $queue = $this->queueStatus();
        $openIncidents = $incidentsQuery->count();

        $alerts = [];
        if ($totalRuns >= 5 && $successRate < 80.0) {
            $alerts[] = ['level' => 'warning', 'code' => 'low_agent_success_rate', 'value' => $successRate];
        }
        if ($queue['failed_jobs'] > 0) {
            $alerts[] = ['level' => 'warning', 'code' => 'failed_jobs_pending', 'value' => $queue['failed_jobs']];
        }
        if ($openIncidents > 0) {
            $alerts[] = ['level' => 'warning', 'code' => 'open_automation_incidents', 'value' => $openIncidents];
        }
        if ($this->killSwitch->isGlobalHalted(KillSwitchService::SCOPE_ALL) || $this->killSwitch->isGlobalHalted(KillSwitchService::SCOPE_AGENT_ENGINE)) {
            $alerts[] = ['level' => 'critical', 'code' => 'global_kill_switch_active'];
        }

        return [
            'period_days' => $days,
            'agents' => [
                'total_runs' => $totalRuns,
                'succeeded' => $succeededRuns,
                'failed_or_fallback' => $failedRuns,
                'handoffs' => $runs->where('handoff', true)->count(),
                'success_rate_pct' => $successRate,
                'avg_latency_ms' => $avgLatency,
                'p95_latency_ms' => $p95Latency,
                'by_agent' => $byAgent,
                'by_model' => $byModel,
            ],
            'delegations' => [
                'total' => $delegations->count(),
                'succeeded' => $delegations->where('status', AgentDelegation::STATUS_SUCCEEDED)->count(),
                'blocked' => $delegationsBlocked,
            ],
            'tools' => [
                'total_runs' => $toolRunsQuery->count(),
                'waiting_approval' => (clone $toolRunsQuery)->where('status', ToolRun::STATUS_WAITING_APPROVAL)->count(),
                'ambiguous' => (clone $toolRunsQuery)->where('status', ToolRun::STATUS_AMBIGUOUS)->count(),
            ],
            'workflows' => [
                'total_runs' => $workflowRunsQuery->count(),
                'waiting' => (clone $workflowRunsQuery)->where('status', WorkflowRun::STATUS_WAITING)->count(),
            ],
            'costs' => ApiUsage::summarize(clone $apiUsageQuery),
            'costs_anthropic' => ApiUsage::summarize((clone $apiUsageQuery)->where('servico', 'anthropic')),
            'costs_other' => ApiUsage::summarize((clone $apiUsageQuery)->where('servico', '!=', 'anthropic')),
            'queue' => $queue,
            'kill_switch' => $this->killSwitch->globalStates(),
            'open_incidents' => $openIncidents,
            'alerts' => $alerts,
        ];
    }

    /** @return array{pending_jobs: int, failed_jobs: int, health: array<string, mixed>} */
    public function queueStatus(): array
    {
        $pending = Schema::hasTable('jobs') ? (int) DB::table('jobs')->count() : 0;
        $failed = Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;

        $health = ['healthy' => true, 'checks' => []];
        if (Schema::hasTable('automation_heartbeats')) {
            try {
                $health = app(OperationHealth::class)->report();
            } catch (\Throwable) {
                $health = ['healthy' => false, 'checks' => []];
            }
        }

        return [
            'pending_jobs' => $pending,
            'failed_jobs' => $failed,
            'health' => $health,
        ];
    }

    /**
     * Recovers failed queued jobs safely (supports dry-run) and records an audit entry.
     *
     * @return array{found: int, retried: int, dry_run: bool, uuids: list<string>}
     */
    public function recoverFailedJobs(int $limit = 20, bool $dryRun = false, ?User $actor = null): array
    {
        $limit = max(1, min(100, $limit));
        if (!Schema::hasTable('failed_jobs')) {
            return ['found' => 0, 'retried' => 0, 'dry_run' => $dryRun, 'uuids' => []];
        }

        $rows = DB::table('failed_jobs')->orderBy('id')->limit($limit)->get(['id', 'uuid', 'queue']);
        $uuids = $rows->pluck('uuid')->filter()->values()->all();
        $retried = 0;

        if (!$dryRun) {
            foreach ($rows as $row) {
                $identifier = $row->uuid ?: (string) $row->id;
                $exit = Artisan::call('queue:retry', ['id' => [$identifier]]);
                if ($exit === 0) {
                    $retried++;
                }
            }
        }

        $this->audit->record(
            action: $dryRun ? 'queue.recovery_preview' : 'queue.recovery_executed',
            actor: $actor,
            targetType: 'failed_jobs',
            context: ['found' => $rows->count(), 'retried' => $retried, 'dry_run' => $dryRun, 'limit' => $limit],
        );

        return [
            'found' => $rows->count(),
            'retried' => $retried,
            'dry_run' => $dryRun,
            'uuids' => $uuids,
        ];
    }

    /** Tenant-scoped observability combined with billing ledger summary. */
    public function forEmpresa(Empresa $empresa, int $days = 30): array
    {
        return [
            'metrics' => $this->metrics([$empresa->id], $days),
            'usage' => $this->ledger->summary($empresa),
        ];
    }
}
