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

/** /piloto: turns the autopilot on, sets its limits and the agenda, and shows what it did. */
class AutopilotPanel extends Component
{
    /** The scheduler runs every 10 minutes: after this without a round, it is probably not running. */
    private const STALE_MINUTES = 30;

    #[Locked]
    public Empresa $empresa;

    public int $abordagensDia = 10;
    public int $buscasDia = 2;
    public string $gastoDia = '2';

    public bool $agendaAtiva = false;
    /** @var list<int|string> */
    public array $agendaDias = [];
    public string $agendaInicio = '09:00';
    public string $agendaFim = '18:00';
    public int $agendaDuracao = 30;
    public int $agendaAntecedencia = 3;
    public int $agendaHorizonte = 14;

    public function mount(): void
    {
        $e = $this->empresa;
        $this->abordagensDia = $e->piloto_abordagens_dia;
        $this->buscasDia = $e->piloto_buscas_dia;
        $this->gastoDia = (string) $e->piloto_gasto_dia_usd;
        $this->agendaAtiva = $e->agenda_ativa;
        $this->agendaDias = array_map('strval', $e->agenda_dias ?? AvailabilityService::DEFAULT_DAYS);
        $this->agendaInicio = $e->agenda_inicio;
        $this->agendaFim = $e->agenda_fim;
        $this->agendaDuracao = $e->agenda_duracao;
        $this->agendaAntecedencia = $e->agenda_antecedencia_horas;
        $this->agendaHorizonte = $e->agenda_horizonte_dias;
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
        return $this->empresa->meetings()->where('status', Meeting::SCHEDULED)->with('lead:id,nome,telefone');
    }

    public function render(AutopilotService $autopilot, AvailabilityService $availability)
    {
        $e = $this->empresa;

        return view('livewire.autopilot.autopilot-panel', [
            'blockers'   => $autopilot->blockers($e),
            'stale'      => $e->piloto_ativo && (!$e->piloto_ultima_execucao_at || $e->piloto_ultima_execucao_at->lt(now()->subMinutes(self::STALE_MINUTES))),
            'stats'      => [
                'autopilot_stat_queued'     => $autopilot->queuedToday($e) . ' / ' . $e->piloto_abordagens_dia,
                'autopilot_stat_candidates' => $autopilot->candidates($e)->count(),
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
