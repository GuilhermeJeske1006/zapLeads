<?php

namespace App\Services\PostSale;

use App\Models\CustomerMilestone as Milestone;
use App\Models\Empresa;
use App\Models\Meeting;
use App\Models\VeddiCliente;

final class ImplementationWatch
{
    /** Internal review only. Missing events may also indicate an integration delay. */
    public function pending(Empresa $company)
    {
        $started = fn ($q) => $q->whereIn('marco', [Milestone::TRIAL, Milestone::ACTIVATED]);
        $upcoming = fn ($q) => $q->where('empresa_id', $company->id)
            ->where('status', Meeting::SCHEDULED)->where('starts_at', '>', now());

        return VeddiCliente::where('empresa_id', $company->id)
            ->where(function ($query) use ($started, $upcoming) {
                $query->where(function ($q) use ($started) {
                    $q->whereIn('etapa', [VeddiCliente::ETAPA_TRIAL, VeddiCliente::ETAPA_ATIVO])
                        ->where(function ($risks) use ($started) {
                            foreach ([Milestone::MENU => 1, Milestone::FIRST_ORDER => 3] as $marker => $days) {
                                $risks->orWhere(fn ($r) => $r
                                    ->whereHas('milestones', fn ($m) => $started($m)->where('occurred_at', '<=', now()->subDays($days)))
                                    ->whereDoesntHave('milestones', fn ($m) => $m->where('marco', $marker)));
                            }
                            $risks->orWhere(fn ($r) => $r->where('etapa', VeddiCliente::ETAPA_TRIAL)
                                ->whereHas('milestones', fn ($m) => $m->where('marco', Milestone::TRIAL)
                                    ->where('occurred_at', '<=', now()->subDays(5))));
                        });
                })->orWhere(fn ($q) => $q->where('etapa', VeddiCliente::ETAPA_CANCELADO)
                    ->whereHas('lead.meetings', $upcoming));
            })
            ->with('milestones')->orderByDesc('ultimo_evento_em')->limit(10)->get()
            ->map(function ($client) {
                $marks = $client->milestones->pluck('occurred_at', 'marco');
                $since = $marks->only([Milestone::TRIAL, Milestone::ACTIVATED])->min();
                $issues = $client->etapa === VeddiCliente::ETAPA_CANCELADO ? ['meeting'] : array_keys(array_filter([
                    'menu' => !isset($marks[Milestone::MENU]),
                    'order' => !isset($marks[Milestone::FIRST_ORDER]) && $since <= now()->subDays(3),
                    'trial' => $client->etapa === VeddiCliente::ETAPA_TRIAL && isset($marks[Milestone::TRIAL])
                        && $marks[Milestone::TRIAL] <= now()->subDays(5),
                ]));

                return ['name' => $client->nome ?: $client->external_company_id, 'issues' => $issues];
            });
    }
}
