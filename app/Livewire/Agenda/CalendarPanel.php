<?php

namespace App\Livewire\Agenda;

use App\Services\Tenancy\TenantContext;
use App\Models\Empresa;
use App\Models\Meeting;
use App\Services\Agenda\MeetingService;
use App\Services\Simulator\SimulatorSandbox;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Url;
use Livewire\Component;

class CalendarPanel extends Component
{
    #[Url]
    public string $month = '';

    #[Url]
    public string $source = 'real';

    private function empresa(): Empresa
    {
        return app(TenantContext::class)->empresa() ?? auth()->user()->resolvedEmpresa() ?? abort(403);
    }

    private function monthStart(): CarbonImmutable
    {
        $timezone = $this->empresa()->timezone ?: config('app.timezone');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) || (int) substr($this->month, 0, 4) < 1900 || (int) substr($this->month, 0, 4) > 2100) {
            $this->month = CarbonImmutable::now($timezone)->format('Y-m');
        }

        return CarbonImmutable::parse($this->month.'-01', $timezone)->startOfDay();
    }

    public function moveMonth(int $direction): void
    {
        $this->month = $this->monthStart()->addMonths(max(-1, min(1, $direction)))->format('Y-m');
    }

    public function today(): void
    {
        $this->month = '';
        $this->monthStart();
    }

    public function cancel(int $id, MeetingService $service): void
    {
        abort_unless($this->source === 'real', 403);
        $service->cancel($this->empresa()->meetings()->find($id) ?? abort(404), notify: false);
    }

    public function close(int $id, string $status, MeetingService $service): void
    {
        abort_unless($this->source === 'real', 403);
        $meeting = $this->empresa()->meetings()->find($id) ?? abort(404);
        if ($meeting->ends_at->isPast()) {
            $service->close($meeting, $status);
        }
    }

    public function render()
    {
        $empresa = $this->empresa();
        $start = $this->monthStart();
        $from = $start->startOfWeek(CarbonImmutable::MONDAY);
        $until = $start->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);
        $simulation = $this->source === 'simulation';
        abort_unless(in_array($this->source, ['real', 'simulation'], true), 404);
        abort_if($simulation && !config('simulator.enabled'), 404);

        $read = function (Empresa $owner) use ($from, $until) {
            $timezone = $owner->timezone ?: config('app.timezone');

            return $owner->meetings()->with(['lead:id,nome,telefone', 'seller:id,nome'])
                ->where('starts_at', '<=', $until->setTimezone(config('app.timezone')))
                ->where('ends_at', '>', $from->setTimezone(config('app.timezone')))
                ->orderBy('starts_at')->get()->map(fn (Meeting $meeting) => [
                    'id' => $meeting->id,
                    'name' => $meeting->lead?->nome,
                    'phone' => $meeting->lead?->telefone,
                    'seller' => $meeting->seller?->nome,
                    'date' => $meeting->starts_at->setTimezone($timezone)->format('Y-m-d'),
                    'time' => $meeting->starts_at->setTimezone($timezone)->format('H:i'),
                    'end' => $meeting->ends_at->setTimezone($timezone)->format('H:i'),
                    'past' => $meeting->ends_at->isPast(),
                    'status' => $meeting->status,
                    'sync' => $meeting->sync_status,
                    'conference' => $meeting->conferencia_url,
                ])->all();
        };

        $sandbox = app(SimulatorSandbox::class);
        $available = config('simulator.enabled') && $sandbox->exists($empresa->id);
        $events = $simulation
            ? ($available ? $sandbox->run($empresa->id, fn () => $read(Empresa::firstOrFail())) : [])
            : $read($empresa);
        $days = [];
        for ($day = $from; $day->lte($until); $day = $day->addDay()) {
            $days[] = $day;
        }

        return view('livewire.agenda.calendar-panel', [
            'start' => $start,
            'days' => $days,
            'events' => collect($events)->groupBy('date'),
            'count' => count(array_filter($events, fn ($event) => str_starts_with($event['date'], $this->month) && $event['status'] === Meeting::SCHEDULED)),
            'simulation' => $simulation,
            'simulationAvailable' => $available,
            'enabled' => $empresa->agenda_ativa,
            'timezone' => $empresa->timezone ?: config('app.timezone'),
        ]);
    }
}
