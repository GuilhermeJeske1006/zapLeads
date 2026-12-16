<?php

namespace App\Livewire\Autopilot;

use App\Services\Tenancy\TenantContext;
use App\Models\Empresa;
use App\Models\Seller;
use App\Services\Agenda\SellerCalendar;
use Carbon\CarbonImmutable;
use Livewire\Component;

/** In /calendario: who takes meetings and the calendar each one connects. */
class SellersPanel extends Component
{
    public ?int $editingId = null;

    public string $nome = '';

    public string $email = '';

    public string $calendarUrl = '';

    public function save(SellerCalendar $calendar): void
    {
        $data = $this->validate([
            'nome'        => 'required|string|max:80',
            'email'       => 'nullable|email|max:190',
            'calendarUrl' => ['nullable', 'string', 'max:2000', 'regex:~^\s*(https?|webcals?)://\S+\s*$~i'],
        ], ['calendarUrl.regex' => __('sellers.calendar_invalid_url')], [
            'nome'  => __('sellers.name'),
            'email' => __('sellers.email'),
        ]);

        $seller = $this->editingId
            ? $this->empresa()->sellers()->findOrFail($this->editingId)
            : new Seller(['empresa_id' => $this->empresa()->id]);

        $seller->fill(['nome' => trim($data['nome']), 'email' => trim((string) $data['email']) ?: null]);
        // The saved address is never sent back to the browser: blank keeps it.
        $url = trim((string) $data['calendarUrl']);
        if ($url !== '') {
            $seller->fill(['calendar_url' => $url, 'calendar_synced_at' => null, 'calendar_error' => null]);
        }
        $seller->save();

        if ($url !== '') {
            $this->read($seller, $calendar);
        }
        $this->cancelEdit();
    }

    public function edit(int $id): void
    {
        $seller = $this->empresa()->sellers()->findOrFail($id);
        $this->resetValidation();
        $this->editingId = $seller->id;
        $this->nome = $seller->nome;
        $this->email = (string) $seller->email;
        $this->calendarUrl = '';
    }

    public function cancelEdit(): void
    {
        $this->reset('editingId', 'nome', 'email', 'calendarUrl');
        $this->resetValidation();
    }

    public function check(int $id, SellerCalendar $calendar): void
    {
        $this->read($this->empresa()->sellers()->findOrFail($id), $calendar);
    }

    public function toggle(int $id): void
    {
        $seller = $this->empresa()->sellers()->findOrFail($id);
        $seller->update(['ativo' => !$seller->ativo]);
    }

    public function remove(int $id): void
    {
        $seller = $this->empresa()->sellers()->findOrFail($id);
        if ($seller->meetings()->scheduled()->where('ends_at', '>', now())->exists()) {
            $this->addError("seller.{$id}", __('sellers.has_meetings'));

            return;
        }
        $seller->delete();
        if ($this->editingId === $id) {
            $this->cancelEdit();
        }
    }

    public function render()
    {
        return view('livewire.autopilot.sellers-panel', [
            'sellers' => $this->empresa()->sellers()->orderBy('nome')->get(),
        ]);
    }

    private function read(Seller $seller, SellerCalendar $calendar): void
    {
        $empresa = $this->empresa();
        $tz = $empresa->timezone ?: config('app.timezone');
        $calendar->busy($seller, $tz, CarbonImmutable::now($tz)->addDays((int) $empresa->agenda_horizonte_dias + 1)->endOfDay(), fresh: true);
    }

    private function empresa(): Empresa
    {
        return app(TenantContext::class)->empresa() ?? auth()->user()->resolvedEmpresa() ?? abort(403);
    }
}
