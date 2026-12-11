<?php

namespace App\Livewire\Agenda;

use App\Models\Empresa;
use Illuminate\Support\Str;
use Livewire\Component;

class ConnectionsPanel extends Component
{
    private function empresa(): Empresa
    {
        return auth()->user()->empresa ?? abort(403);
    }

    public function generateFeed(): void
    {
        $this->empresa()->update(['agenda_token' => Str::random(40)]);
    }

    public function render()
    {
        $empresa = $this->empresa();

        return view('livewire.agenda.connections-panel', [
            'feedUrl' => $empresa->agenda_token ? route('agenda.feed', $empresa->agenda_token) : null,
        ]);
    }
}
