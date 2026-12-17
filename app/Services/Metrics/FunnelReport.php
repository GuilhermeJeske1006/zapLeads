<?php

namespace App\Services\Metrics;

use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadMilestone;
use App\Models\OpportunityTask;
use App\Models\OutreachAttempt;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The prospecting funnel of an empresa: the leads its searches found (in a period, or in one search)
 * and how far each got. A stage counts every lead that reached it, even if it moved on or was
 * dropped later: a lead discarded after replying still counts as approached and replied.
 */
class FunnelReport
{
    public const STAGES = ['buscados', 'whatsapp', 'abordados', 'responderam', 'reuniao', 'convertidos'];

    /** Lead statuses at or past each stage ("descartado" says nothing about how far the lead got). */
    private const APPROACHED = ['abordado', 'respondeu', 'reuniao', 'proposta', 'convertido'];

    private const REPLIED = ['respondeu', 'reuniao', 'proposta', 'convertido'];

    private const MEETING = ['reuniao', 'proposta', 'convertido'];

    /**
     * Leads per stage. With $searchId the search is the cohort; otherwise the leads found in the
     * last $days days (all of them when null).
     *
     * @return array<string, int> by STAGES
     */
    public function funnel(Empresa $empresa, ?int $days = null, ?int $searchId = null): array
    {
        $counts = array_fill_keys(self::STAGES, 0);

        $empresa->leads()
            ->where('source', 'internet')
            ->when($searchId, fn ($q) => $q->where('prospecting_search_id', $searchId))
            ->when(! $searchId && $days, fn ($q) => $q->where('created_at', '>=', now()->subDays($days)))
            ->select(['id', 'status', 'enrichment_status', 'contact_confidence', 'telefone_e164'])
            ->with('milestones')
            ->withExists(['meetings as teve_reuniao'])
            ->withExists([
                'outreachAttempts as foi_abordado',
                'outreachAttempts as respondeu_abordagem' => fn ($q) => $q->whereNotNull('responded_at'),
            ])
            ->lazyById(500)
            ->each(function (Lead $lead) use (&$counts) {
                $counts['buscados']++;
                $counts['whatsapp'] += (int) $lead->hasProbableWhatsApp();
                $stages = $lead->milestones->pluck('stage');
                $counts['abordados'] += (int) ($lead->foi_abordado || $stages->contains('abordados') || in_array($lead->status, self::APPROACHED, true));
                $counts['responderam'] += (int) ($lead->respondeu_abordagem || $stages->contains('responderam') || in_array($lead->status, self::REPLIED, true));
                $counts['reuniao'] += (int) ($lead->teve_reuniao || $stages->contains('reuniao') || in_array($lead->status, self::MEETING, true));
                $counts['convertidos'] += (int) ($stages->contains('convertidos') || $lead->status === 'convertido');
            });

        return $counts;
    }

    /**
     * Replies to the empresa's API messages by WhatsApp template (any cadence step).
     *
     * @return list<array{template: string, envios: int, respostas: int, taxa: ?float}>
     */
    public function byTemplate(int $empresaId): array
    {
        return OutreachAttempt::query()
            ->join('whatsapp_templates', 'whatsapp_templates.id', '=', 'outreach_attempts.whatsapp_template_id')
            ->where('outreach_attempts.empresa_id', $empresaId)
            ->groupBy('whatsapp_templates.id', 'whatsapp_templates.nome')
            ->orderByDesc('envios')
            ->get([
                'whatsapp_templates.nome as template',
                DB::raw('count(*) as envios'),
                DB::raw('count(outreach_attempts.responded_at) as respostas'),
            ])
            ->map(fn ($row) => self::rate($row->template, (int) $row->envios, (int) $row->respostas, 'template'))
            ->all();
    }

    /**
     * Replies to first messages sent through the API and from the user's own WhatsApp.
     *
     * @return list<array{canal: string, envios: int, respostas: int, taxa: ?float}>
     */
    public function byChannel(int $empresaId): array
    {
        return OutreachAttempt::where('empresa_id', $empresaId)
            ->where('etapa', 0)
            ->groupBy('canal')
            ->orderBy('canal')
            ->get(['canal', DB::raw('count(*) as envios'), DB::raw('count(responded_at) as respostas')])
            ->map(fn ($row) => self::rate($row->canal, (int) $row->envios, (int) $row->respostas, 'canal'))
            ->all();
    }

    /** Event counts use event dates; acquisition cohorts remain available through funnel(). */
    public function outcomes(int $empresaId, ?CarbonInterface $since = null): array
    {
        $metrics = [];
        foreach (['interesse' => 'interested', 'compareceu' => 'attended', 'proposta' => 'proposals', 'convertidos' => 'won'] as $stage => $key) {
            $metrics[$key] = LeadMilestone::where('empresa_id', $empresaId)->where('stage', $stage)
                ->when($since, fn ($q) => $q->where('reached_at', '>=', $since))->count();
        }
        // Opt-ins recorded for commercial contact (form, landing, CTWA...), not the support-only ones.
        $metrics['opt_ins'] = \App\Models\ContactPermission::where('empresa_id', $empresaId)
            ->whereIn('purpose', \App\Models\ContactPermission::COMMERCIAL_PURPOSES)
            ->when($since, fn ($q) => $q->where('granted_at', '>=', $since))
            ->distinct()->count('telefone_e164');
        // Meetings by recorded result: "no result" is neither held nor a no-show.
        $meetings = \App\Models\Meeting::where('empresa_id', $empresaId)->where('starts_at', '<', now())
            ->when($since, fn ($q) => $q->where('starts_at', '>=', $since))
            ->groupBy('resultado')->selectRaw('resultado, count(*) as total')->pluck('total', 'resultado');
        $metrics['meetings_held'] = (int) ($meetings[\App\Models\Meeting::RESULT_HELD] ?? 0);
        $metrics['no_show'] = (int) ($meetings[\App\Models\Meeting::RESULT_NO_SHOW] ?? 0);
        $metrics['meetings_unknown'] = (int) ($meetings[\App\Models\Meeting::RESULT_UNKNOWN] ?? 0);
        // Post-sale facts confirmed by Veddi events.
        foreach (['trials' => \App\Models\CustomerMilestone::TRIAL, 'activated' => \App\Models\CustomerMilestone::ACTIVATED] as $key => $marco) {
            $metrics[$key] = \App\Models\CustomerMilestone::where('empresa_id', $empresaId)->where('marco', $marco)
                ->when($since, fn ($q) => $q->where('occurred_at', '>=', $since))->count();
        }
        $handoffs = \App\Models\HandoffCase::where('empresa_id', $empresaId)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->groupBy('motivo')->selectRaw('motivo, count(*) as total')->orderByDesc('total')->pluck('total', 'motivo');
        $metrics['handoffs'] = $handoffs->isEmpty() ? 0 : $handoffs
            ->map(fn ($count, $motivo) => __('handoff.motivo_' . $motivo) . ' ' . $count)->take(4)->implode(' · ');
        $metrics['overdue'] = OpportunityTask::where('empresa_id', $empresaId)->where('status', 'open')->where('due_at', '<', now())->count();
        $cost = (float) ApiUsage::where('empresa_id', $empresaId)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))->sum('custo_usd');
        $metrics['cost_per_attended'] = $metrics['attended'] ? 'US$ '.number_format($cost / $metrics['attended'], 4) : '—';
        $metrics['cost_per_held'] = $metrics['meetings_held'] ? 'US$ '.number_format($cost / $metrics['meetings_held'], 4) : '—';

        return $metrics;
    }

    /** Acquisition cohorts; only attributed API costs, with shared search costs split across its leads. */
    public function segments(Empresa $empresa, string $dimension = 'source', ?int $days = null, ?int $searchId = null): array
    {
        if (! in_array($dimension, ['source', 'city', 'cnae', 'size'], true)) {
            $dimension = 'source';
        }
        $groups = [];
        $empresa->leads()->where('source', 'internet')->select('leads.*')
            ->when($searchId, fn ($q) => $q->where('prospecting_search_id', $searchId))
            ->when(! $searchId && $days, fn ($q) => $q->where('created_at', '>=', now()->subDays($days)))
            ->selectSub(ApiUsage::query()->selectRaw('coalesce(sum(custo_usd), 0)')
                ->where('empresa_id', $empresa->id)->whereColumn('lead_id', 'leads.id'), 'lead_cost')
            ->selectSub(ApiUsage::query()->selectRaw('coalesce(sum(custo_usd), 0)')
                ->where('empresa_id', $empresa->id)->whereNull('lead_id')
                ->whereColumn('prospecting_search_id', 'leads.prospecting_search_id'), 'search_cost')
            ->selectSub(Lead::query()->from('leads as cohort')->selectRaw('count(*)')
                ->where('cohort.empresa_id', $empresa->id)->where('cohort.source', 'internet')
                ->whereColumn('cohort.prospecting_search_id', 'leads.prospecting_search_id'), 'search_leads')
            ->with('milestones')->lazyById(500)->each(function (Lead $lead) use (&$groups, $dimension) {
                $label = match ($dimension) {
                    'city' => $lead->cidade,
                    'cnae' => $lead->dossie['cnae'] ?? null,
                    'size' => $lead->is_mei ? 'MEI' : $lead->porte,
                    default => $lead->external_source,
                };
                if (is_array($label)) {
                    $label = $label['codigo'] ?? null;
                }
                if ($dimension === 'cnae' && is_string($label) && preg_match('/^(\d{4})-?(\d)\/?(\d{2})/', $label, $code)) {
                    $label = $code[1].$code[2].$code[3];
                }
                $label = (string) ($label ?: '—');
                $groups[$label] ??= ['segment' => $label, 'leads' => 0, 'attended' => 0, 'won' => 0, 'cost_usd' => 0.0];
                $row = &$groups[$label];
                $row['leads']++;
                $stages = $lead->milestones->filter(fn ($m) => $m->empresa_id === $lead->empresa_id && $m->reached_at->gte($lead->created_at))->pluck('stage');
                $row['attended'] += (int) $stages->contains('compareceu');
                $row['won'] += (int) $stages->contains('convertidos');
                $row['cost_usd'] += (float) $lead->lead_cost + ($lead->search_leads ? (float) $lead->search_cost / $lead->search_leads : 0);
            });
        foreach ($groups as &$row) {
            $row['cost_per_attended'] = $row['attended'] ? $row['cost_usd'] / $row['attended'] : null;
            $row['cost_per_won'] = $row['won'] ? $row['cost_usd'] / $row['won'] : null;
        }

        return array_values(collect($groups)->sortByDesc('leads')->all());
    }

    private static function rate(string $label, int $envios, int $respostas, string $key): array
    {
        return [$key => $label, 'envios' => $envios, 'respostas' => $respostas, 'taxa' => $envios > 0 ? (float) $respostas / $envios : null];
    }
}
