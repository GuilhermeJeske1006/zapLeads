<?php

namespace App\Livewire\Handoff;

use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Services\Handoff\HandoffService;
use App\Services\Tenancy\TenantContext;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** /atendimento/casos: the handover queue, with protocol, reason, summary and the actions a person takes. */
class CasesPanel extends Component
{
    use WithPagination;

    #[Url(as: 'status')]
    public string $filtro = 'abertos';

    #[Url(as: 'q')]
    public string $busca = '';

    public function updatedFiltro(): void
    {
        $this->resetPage();
    }

    public function updatedBusca(): void
    {
        $this->resetPage();
    }

    public function take(int $id, HandoffService $handoffs): void
    {
        $case = $this->case($id);
        $handoffs->take($case, auth()->id());
        $this->done($case, HandoffCase::EM_ATENDIMENTO, 'handoff.taken_toast');
    }

    public function resolve(int $id, HandoffService $handoffs): void
    {
        $case = $this->case($id);
        $handoffs->close($case, HandoffCase::RESOLVIDO);
        $this->done($case, HandoffCase::RESOLVIDO, 'handoff.resolved_toast');
    }

    public function handBack(int $id, HandoffService $handoffs): void
    {
        $case = $this->case($id);
        $handoffs->close($case, HandoffCase::DEVOLVIDO);
        $this->done($case, HandoffCase::DEVOLVIDO, 'handoff.handed_back_toast');
    }

    private function done(HandoffCase $case, string $status, string $message): void
    {
        if ($case->wasChanged('status') && $case->status === $status) {
            $this->dispatch('toast', type: 'success', message: __($message, ['protocolo' => $case->protocolo]));
        }
    }

    public function render()
    {
        $empresa = $this->empresa();
        $term = trim($this->busca);
        $digits = preg_replace('/\D/', '', $term);

        $cases = HandoffCase::where('empresa_id', $empresa->id)
            ->when($this->filtro === 'abertos', fn ($q) => $q->open())
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('protocolo', strtoupper($term))
                ->orWhereHas('lead', fn ($l) => $l->whereLike('nome', '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%'))
                ->when(strlen($digits) >= 4 && !str_contains(strtoupper($term), '-'), fn ($w) => $w->orWhereHas('conversation', fn ($c) => $c->where('telefone_e164', 'like', "%{$digits}%")))))
            ->with(['lead:id,nome', 'conversation:id,telefone,telefone_e164,perfil_nome', 'atendente:id,name', 'channel:id,nome'])
            ->orderByRaw("case gravidade when 'alta' then 0 when 'media' then 1 else 2 end")
            ->latest('id')
            ->paginate(20);

        return view('livewire.handoff.cases-panel', ['cases' => $cases, 'country' => $empresa->country ?: 'BR']);
    }

    private function case(int $id): HandoffCase
    {
        return HandoffCase::where('empresa_id', $this->empresa()->id)->findOrFail($id);
    }

    private function empresa(): Empresa
    {
        return app(TenantContext::class)->empresa() ?? auth()->user()->resolvedEmpresa() ?? abort(403);
    }
}
