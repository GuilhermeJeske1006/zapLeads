<?php

namespace App\Livewire\Agenda;

use App\Services\Tenancy\TenantContext;
use App\Models\CalendarConnection;
use App\Models\Empresa;
use App\Services\Agenda\Google\GoogleCalendarClient;
use Illuminate\Support\Str;
use Livewire\Component;

class ConnectionsPanel extends Component
{
    private function empresa(): Empresa
    {
        return app(TenantContext::class)->empresa() ?? auth()->user()->resolvedEmpresa() ?? abort(403);
    }

    public function generateFeed(): void
    {
        $this->empresa()->update(['agenda_token' => Str::random(40)]);
    }

    /** Gives the access back to Google and forgets the tokens; booked meetings stay in the app. */
    public function disconnectGoogle(int $id, GoogleCalendarClient $google): void
    {
        $connection = CalendarConnection::where('empresa_id', $this->empresa()->id)->findOrFail($id);
        $google->revoke($connection);
        $connection->delete();
    }

    public function render(GoogleCalendarClient $google)
    {
        $empresa = $this->empresa();
        $connections = CalendarConnection::where('empresa_id', $empresa->id)->get()->keyBy(fn ($c) => (int) $c->seller_id);

        return view('livewire.agenda.connections-panel', [
            'feedUrl' => $empresa->agenda_token ? route('agenda.feed', $empresa->agenda_token) : null,
            'googleConfigured' => $google->configured(),
            'googleRows' => collect([['seller' => null, 'connection' => $connections->get(0)]])
                ->concat($empresa->sellers()->orderBy('nome')->get()->map(fn ($seller) => ['seller' => $seller, 'connection' => $connections->get($seller->id)])),
        ]);
    }
}
