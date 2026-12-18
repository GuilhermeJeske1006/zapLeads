<?php

namespace App\Livewire\Autopilot;

use App\Jobs\RunAutopilotJob;
use App\Models\Empresa;
use App\Models\Meeting;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
use App\Services\Autopilot\AutopilotService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

/** /piloto: turns the autopilot on, sets its limits and the agenda, and shows what it did. */
class AutopilotPanel extends Component
{
    use WithPagination;

    /** The scheduler runs every 10 minutes: after this without a round, it is probably not running. */
    private const STALE_MINUTES = 30;

    #[Locked]
    public Empresa $empresa;

    public int $abordagensDia = 10;
    public int $buscasDia = 2;
    public string $gastoDia = '2';
    public array $taskResolutions = [];
    public array $taskNextDates = [];

    public function concluirPendencia(int $id): void
    {
        $this->validate([
            "taskResolutions.{$id}" => 'required|string|min:10|max:2000',
            "taskNextDates.{$id}" => 'required|date_format:Y-m-d\\TH:i',
        ]);
        $date = \Carbon\CarbonImmutable::createFromFormat('!Y-m-d\\TH:i', $this->taskNextDates[$id], $this->empresa->timezone ?: config('app.timezone'));
        if (!$date->isFuture() || $date->gt(now()->addDays(90))) {
            $this->addError("taskNextDates.{$id}", __('prospecting.next_date_invalid'));
            return;
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($id, $date) {
            $task = \App\Models\OpportunityTask::where('empresa_id', $this->empresa->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($task->status !== 'open') {
                return;
            }
            $task->update(['status' => 'done', 'completed_at' => now(), 'resolution' => $this->taskResolutions[$id]]);
            if (!$task->lead->isOptedOut() && !in_array($task->lead->status, ['descartado', 'convertido'], true)) {
                \App\Models\OpportunityTask::firstOrCreate(['empresa_id' => $this->empresa->id, 'source_key' => 'manual:'.$task->id], [
                    'lead_id' => $task->lead_id, 'assigned_to' => $this->empresa->user_id,
                    'kind' => 'manual_follow_up', 'due_at' => $date->setTimezone(config('app.timezone')),
                ]);
            }
        });
        unset($this->taskResolutions[$id], $this->taskNextDates[$id]);
    }

    public bool $agendaAtiva = false;
    /** @var list<int|string> */
    public array $agendaDias = [];
    public string $agendaInicio = '09:00';
    public string $agendaFim = '18:00';
    public int $agendaDuracao = 30;
    public int $agendaAntecedencia = 3;
    public int $agendaHorizonte = 14;

    public int $silencioCutucar = 15;
    public int $silencioAvisar = 60;
    public string $botStart = '';
    public string $botEnd = '';

    public function saveBotHours(): void
    {
        $this->validate([
            'botStart' => 'nullable|required_with:botEnd|date_format:H:i',
            'botEnd' => 'nullable|required_with:botStart|date_format:H:i|after:botStart',
        ], attributes: ['botStart' => __('Início'), 'botEnd' => __('Fim')]);

        $this->empresa->update([
            'bot_horario_inicio' => $this->botStart ? $this->botStart.':00' : null,
            'bot_horario_fim' => $this->botEnd ? $this->botEnd.':59' : null,
        ]);
        $this->dispatch('toast', type: 'success', message: __('messages.saved'));
    }

    public int $botEsperaMin = 8;
    public int $botEsperaMax = 25;

    public function salvarEsperaResposta(): void
    {
        $this->validate([
            'botEsperaMin' => 'required|integer|min:0|max:600',
            'botEsperaMax' => 'required|integer|min:0|max:600|gte:botEsperaMin',
        ], attributes: [
            'botEsperaMin' => __('silence.reply_delay_min'),
            'botEsperaMax' => __('silence.reply_delay_max'),
        ]);

        $this->empresa->update([
            'bot_espera_min_seg' => $this->botEsperaMin,
            'bot_espera_max_seg' => $this->botEsperaMax,
        ]);

        $this->dispatch('toast', type: 'success', message: __('messages.saved'));
    }

    public function salvarSilencio(): void
    {
        $this->validate([
            'silencioCutucar' => 'required|integer|min:0|max:720',
            'silencioAvisar'  => 'required|integer|min:0|max:1440',
        ], attributes: [
            'silencioCutucar' => __('silence.nudge_after'),
            'silencioAvisar'  => __('silence.alert_after'),
        ]);

        $this->empresa->update([
            'silencio_cutucar_min' => $this->silencioCutucar,
            'silencio_avisar_min'  => $this->silencioAvisar,
        ]);

        $this->dispatch('toast', type: 'success', message: __('messages.saved'));
    }

    public function mount(): void
    {
        $e = $this->empresa;
        $this->botStart = substr((string) $e->bot_horario_inicio, 0, 5);
        $this->botEnd = substr((string) $e->bot_horario_fim, 0, 5);
        $this->abordagensDia = $e->piloto_abordagens_dia;
        $this->buscasDia = $e->piloto_buscas_dia;
        $this->gastoDia = (string) $e->piloto_gasto_dia_usd;
        $this->silencioCutucar = $e->silencio_cutucar_min;
        $this->silencioAvisar = $e->silencio_avisar_min;
        [$this->botEsperaMin, $this->botEsperaMax] = $e->replyDelayRangeSeconds();
        $this->atendimentoDia = (string) $e->piloto_atendimento_dia_usd;
        $this->resumoFrequencia = $e->piloto_resumo_frequencia;
        $this->retornoBotHoras = (int) $e->piloto_retorno_bot_horas;
        $this->autoEncerrarReuniaoHoras = (int) $e->reuniao_auto_encerrar_horas;
        $this->notificarDonoWhatsapp = (bool) $e->notificar_dono_whatsapp;
        $this->notificarDonoTelefone = (string) ($e->notificar_dono_telefone ?? '');
        $this->botFluxoCompletoIa = (bool) $e->bot_fluxo_completo_ia;
        $this->agendaAtiva = $e->agenda_ativa;
        $this->agendaDias = array_map('strval', $e->agenda_dias ?? AvailabilityService::DEFAULT_DAYS);
        $this->agendaInicio = $e->agenda_inicio;
        $this->agendaFim = $e->agenda_fim;
        $this->agendaDuracao = $e->agenda_duracao;
        $this->agendaAntecedencia = $e->agenda_antecedencia_horas;
        $this->agendaHorizonte = $e->agenda_horizonte_dias;
    }

    public string $atendimentoDia = '1';
    public string $resumoFrequencia = 'daily';
    public int $retornoBotHoras = 0;
    public int $autoEncerrarReuniaoHoras = 0;
    public bool $notificarDonoWhatsapp = false;
    public string $notificarDonoTelefone = '';
    public bool $botFluxoCompletoIa = false;

    public function ativarOperacao(\App\Services\Autopilot\OperationControl $control): void
    {
        $control->activate($this->empresa);
        $this->empresa->refresh();
    }

    public function ativarModoAutonomoTotal(\App\Services\Autopilot\OperationControl $control): void
    {
        $control->activate($this->empresa, fullAuto: true);
        $this->empresa->refresh();
        $this->retornoBotHoras = (int) $this->empresa->piloto_retorno_bot_horas;
        $this->autoEncerrarReuniaoHoras = (int) $this->empresa->reuniao_auto_encerrar_horas;
        $this->notificarDonoWhatsapp = (bool) $this->empresa->notificar_dono_whatsapp;
        $this->dispatch('toast', type: 'success', message: __('operations.full_auto_activated'));
    }

    public function pausarOperacao(\App\Services\Autopilot\OperationControl $control): void
    {
        $control->pause($this->empresa);
        $this->empresa->refresh();
    }

    public function salvarSupervisao(): void
    {
        $this->validate([
            'atendimentoDia' => 'required|numeric|min:0.1|max:100',
            'resumoFrequencia' => 'required|in:daily,weekly',
            'retornoBotHoras' => 'required|integer|min:0|max:720',
            'autoEncerrarReuniaoHoras' => 'required|integer|min:0|max:168',
            'notificarDonoWhatsapp' => 'boolean',
            'notificarDonoTelefone' => 'nullable|string|max:32',
            'botFluxoCompletoIa' => 'boolean',
        ]);
        $telefone = trim($this->notificarDonoTelefone);
        $this->empresa->update([
            'piloto_atendimento_dia_usd' => $this->atendimentoDia,
            'piloto_resumo_frequencia' => $this->resumoFrequencia,
            'piloto_retorno_bot_horas' => $this->retornoBotHoras,
            'reuniao_auto_encerrar_horas' => $this->autoEncerrarReuniaoHoras,
            'notificar_dono_whatsapp' => $this->notificarDonoWhatsapp,
            'notificar_dono_telefone' => $telefone !== '' ? $telefone : null,
            'bot_fluxo_completo_ia' => $this->botFluxoCompletoIa,
        ]);
        $this->dispatch('toast', type: 'success', message: __('messages.saved'));
    }

    public function alternarPiloto(AutopilotService $autopilot): void
    {
        $ligar = !$this->empresa->piloto_ativo;

        if ($ligar && $autopilot->blockers($this->empresa) !== []) {
            $this->dispatch('toast', type: 'error', message: __('messages.autopilot_fix_first'));
            return;
        }

        $this->empresa->update(['piloto_ativo' => $ligar]);

        if ($ligar) {
            RunAutopilotJob::dispatch($this->empresa->id);
        } else {
            $this->warnAboutScheduled();
        }
    }

    /** Turning something off doesn't unschedule what was already approved: say so. */
    private function warnAboutScheduled(): void
    {
        $total = $this->empresa->outreachDrafts()->where('status', 'approved')->count();
        if ($total > 0) {
            $this->dispatch('toast', type: 'info', message: trans_choice('messages.autopilot_still_scheduled', $total, ['count' => $total]));
        }
    }

    /** Messages leave without anyone reading them first: the screen asks to confirm. */
    public function alternarEnvioAutomatico(): void
    {
        $this->empresa->update(['prospeccao_envio_automatico' => !$this->empresa->prospeccao_envio_automatico]);

        if (!$this->empresa->prospeccao_envio_automatico) {
            $this->warnAboutScheduled();
        }
    }

    /** Only the first message to a contact the lead's team passed on leaves unreviewed. */
    public function alternarIndicacaoAutomatica(): void
    {
        $this->empresa->update(['indicacao_envio_automatico' => !$this->empresa->indicacao_envio_automatico]);
    }

    /**
     * B2B prospecting on legitimate interest: turning it on records who confirmed the assessment,
     * when and its version; turning it off clears it, and numbers without a permission wait again.
     */
    public function alternarLegitimoInteresse(): void
    {
        $on = $this->empresa->legitimo_interesse_em === null;
        $this->empresa->forceFill([
            'legitimo_interesse_em' => $on ? now() : null,
            'legitimo_interesse_por' => $on ? auth()->id() : null,
            'legitimo_interesse_versao' => $on ? (string) config('prospecting.legitimate_interest_version') : null,
        ])->save();
    }

    public function alternarBot(): void
    {
        $this->empresa->update(['bot_ativo' => !$this->empresa->bot_ativo]);
    }

    public function salvarLimites(): void
    {
        $this->validate([
            'abordagensDia' => 'required|integer|min:1|max:50',
            'buscasDia'     => 'required|integer|min:0|max:10',
            'gastoDia'      => 'required|numeric|min:0.1|max:100',
        ], attributes: [
            'abordagensDia' => __('messages.autopilot_per_day'),
            'buscasDia'     => __('messages.autopilot_searches_per_day'),
            'gastoDia'      => __('messages.autopilot_budget'),
        ]);

        $this->empresa->update([
            'piloto_abordagens_dia' => $this->abordagensDia,
            'piloto_buscas_dia'     => $this->buscasDia,
            'piloto_gasto_dia_usd'  => (float) $this->gastoDia,
        ]);

        $this->dispatch('toast', type: 'success', message: __('messages.saved'));
    }

    public function salvarAgenda(): void
    {
        $this->validate([
            'agendaDias'         => 'required|array|min:1',
            'agendaDias.*'       => 'integer|between:1,7',
            'agendaInicio'       => 'required|date_format:H:i',
            'agendaFim'          => 'required|date_format:H:i|after:agendaInicio',
            'agendaDuracao'      => 'required|integer|min:10|max:240',
            'agendaAntecedencia' => 'required|integer|min:0|max:168',
            'agendaHorizonte'    => 'required|integer|min:1|max:60',
        ], attributes: [
            'agendaDias'         => __('messages.agenda_days'),
            'agendaInicio'       => __('messages.agenda_from'),
            'agendaFim'          => __('messages.agenda_to'),
            'agendaDuracao'      => __('messages.agenda_length'),
            'agendaAntecedencia' => __('messages.agenda_notice'),
            'agendaHorizonte'    => __('messages.agenda_horizon'),
        ]);

        $dias = array_values(array_unique(array_map('intval', $this->agendaDias)));
        sort($dias);

        $this->empresa->update([
            'agenda_ativa'              => $this->agendaAtiva,
            'agenda_dias'               => $dias,
            'agenda_inicio'             => $this->agendaInicio,
            'agenda_fim'                => $this->agendaFim,
            'agenda_duracao'            => $this->agendaDuracao,
            'agenda_antecedencia_horas' => $this->agendaAntecedencia,
            'agenda_horizonte_dias'     => $this->agendaHorizonte,
        ]);

        $this->dispatch('toast', type: 'success', message: __('messages.saved'));
    }

    /** A new secret address; the old one stops working. */
    public function gerarLinkAgenda(): void
    {
        $this->empresa->update(['agenda_token' => Str::random(40)]);
    }

    public function cancelarReuniao(int $id, MeetingService $meetings): void
    {
        if ($meeting = $this->empresa->meetings()->find($id)) {
            $meetings->cancel($meeting, notify: false);
        }
    }

    public function encerrarReuniao(int $id, string $status, MeetingService $meetings): void
    {
        if ($meeting = $this->empresa->meetings()->find($id)) {
            $meetings->close($meeting, $status);
        }
    }

    private function scheduledMeetings(): HasMany
    {
        return $this->empresa->meetings()->where('status', Meeting::SCHEDULED)->with('lead:id,nome,telefone', 'seller:id,nome');
    }

    public function render(AutopilotService $autopilot, AvailabilityService $availability)
    {
        $e = $this->empresa;

        $funnel = $autopilot->selectionFunnel($e);

        return view('livewire.autopilot.autopilot-panel', [
            'implementation' => app(\App\Services\PostSale\ImplementationWatch::class)->pending($e),
            'funnel' => $funnel,
            'outcomes' => app(\App\Services\Metrics\FunnelReport::class)->outcomes($e->id, now()->subDays(30)),
            'readiness' => app(\App\Services\Autopilot\OperationReadiness::class)->report(),
            'tasks' => \App\Models\OpportunityTask::where('empresa_id', $e->id)->where('status', 'open')->with('lead:id,nome')->orderBy('due_at')->orderBy('id')->paginate(10, pageName: 'opportunityPage'),
            'overdueTasks' => \App\Models\OpportunityTask::where('empresa_id', $e->id)->where('status', 'open')->where('due_at', '<', now())->count(),
            'incidents' => \App\Models\AutomationIncident::where('empresa_id', $e->id)->whereNull('resolved_at')->latest('id')->limit(20)->get(),
            'runs' => \App\Models\AutopilotRun::where('empresa_id', $e->id)->latest('id')->limit(10)->get(),
            'blockers'   => $autopilot->blockers($e),
            'stale'      => $e->piloto_ativo && (!$e->piloto_ultima_execucao_at || $e->piloto_ultima_execucao_at->lt(now()->subMinutes(self::STALE_MINUTES))),
            'stats'      => [
                'autopilot_stat_queued'     => $autopilot->queuedToday($e) . ' / ' . $e->piloto_abordagens_dia,
                'autopilot_stat_candidates' => $funnel['qualified'],
                'autopilot_stat_review'     => $e->outreachDrafts()->where('status', 'draft')->count(),
                'autopilot_stat_spent'      => 'US$ ' . number_format($autopilot->spentToday($e), 2) . ' / ' . number_format($e->piloto_gasto_dia_usd, 2),
            ],
            // Past ones waiting to be closed, then the next: separate limits, so neither hides the other.
            'meetings'   => $this->scheduledMeetings()->where('ends_at', '<=', now())->orderByDesc('starts_at')->limit(10)->get()->reverse()
                ->concat($this->scheduledMeetings()->where('ends_at', '>', now())->orderBy('starts_at')->limit(50)->get()),
            'events'     => $e->autopilotEvents()->latest('id')->limit(20)->get(),
            'when'       => fn ($date) => $availability->label($e, $date),
            'feedUrl'    => $e->agenda_token ? route('agenda.feed', $e->agenda_token) : null,
        ]);
    }
}
