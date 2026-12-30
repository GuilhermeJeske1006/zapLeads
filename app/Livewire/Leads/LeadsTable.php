<?php

namespace App\Livewire\Leads;

use App\Models\Lead;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use App\Models\Empresa;
use App\Models\WhatsAppChannel;
use App\Services\GeoService;
use App\Services\Prospecting\LeadQuality;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Services\Scoring\LeadScoringService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class LeadsTable extends Component
{
    use WithPagination;

    /** Origin filter => leads.source values. */
    public const ORIGENS = ['internet' => ['internet'], 'manual' => ['manual'], 'catalogo' => ['internal']];

    #[Locked]
    public Empresa $empresa;

    public bool $showSelectChannelModal = false;
    public ?int $pendingLeadId = null;
    public array $channels = [];
    public ?int $selectedChannelId = null;

    public bool $showAddModal = false;
    public string $addNome = '';
    public string $addTelefone = '';
    #[Locked]
    public ?int $matchingLeadId = null;
    public bool $sharedPhone = false;
    public string $addStatus = 'novo';
    public string $addCidade = '';
    public string $addEndereco = '';
    public string $addWebsite = '';

    public bool $geoFilterEnabled = false;
    public ?float $geoLat = null;
    public ?float $geoLng = null;
    public float $geoRadiusKm = 5;
    public string $geoLabel = '';

    public function mount(): void
    {
        $this->geoRadiusKm = (float) ($this->empresa->raio_atendimento ?? 5);
    }

    #[Url(as: 'busca')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $filterStatus = '';

    #[Url(as: 'fonte')]
    public string $filterSource = '';

    #[Url(as: 'ps')]
    public string $filterProspectingSearchId = '';

    #[Url(as: 'cnpj')]
    public string $filterCnpj = '';

    #[Url(as: 'proximo')]
    public bool $filterNearby = false;

    #[Url(as: 'sem_telefone')]
    public bool $missingPhone = false;

    public function updatingMissingPhone(): void
    {
        $this->resetPage();
    }

    #[Url(as: 'score')]
    public string $filterMinScore = '';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterStatus(): void
    {
        $this->resetPage();
    }

    public function updatingFilterSource(): void
    {
        $this->resetPage();
    }

    public function updatingFilterProspectingSearchId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterCnpj(): void
    {
        $this->resetPage();
    }

    public function changeDistance(string $mode): void
    {
        $this->filterNearby = $mode === 'company';
        $this->geoFilterEnabled = $mode === 'map';
        $this->resetPage();
    }

    public function updatingFilterNearby(): void
    {
        $this->resetPage();
    }

    public function updatingFilterMinScore(): void
    {
        $this->resetPage();
    }

    public function updatingGeoFilterEnabled(): void
    {
        $this->resetPage();
    }

    public function updatedGeoFilterEnabled(bool $value): void
    {
        if (!$value) {
            $this->geoLat = null;
            $this->geoLng = null;
            $this->geoLabel = '';
            $this->dispatch('leads-geo-reset');
            return;
        }

        if ($this->geoLat === null && $this->geoLng === null && $this->empresa->latitude && $this->empresa->longitude) {
            $this->geoLat = round((float) $this->empresa->latitude, 7);
            $this->geoLng = round((float) $this->empresa->longitude, 7);
            $this->geoLabel = __('messages.your_company');
        }

        $this->dispatch('leads-geo-open');
    }

    public function updatingGeoRadiusKm(): void
    {
        $this->resetPage();
    }

    public function limparFiltros(): void
    {
        $this->search = '';
        $this->filterStatus = '';
        $this->filterSource = '';
        $this->filterProspectingSearchId = '';
        $this->missingPhone = false;
        $this->filterNearby = false;
        $this->filterCnpj = '';
        $this->filterMinScore = '';
        $this->geoFilterEnabled = false;
        $this->geoLat = null;
        $this->geoLng = null;
        $this->geoRadiusKm = (float) ($this->empresa->raio_atendimento ?? 5);
        $this->geoLabel = '';
        $this->resetPage();
    }

    #[On('lead-updated')]
    public function refresh(): void
    {
        // Re-renders with what the dossier changed.
    }

    public function alterarStatus(int $leadId, string $status): void
    {
        $lead = $this->empresa->leads()->find($leadId);
        if (!$lead || !array_key_exists($status, Lead::STATUSES)) {
            return;
        }

        app(OutreachService::class)->setStatus($lead, $status);
        $this->dispatch('toast', type: 'success', message: __('messages.status_updated'));
    }

    public function deleteLead(int $leadId): void
    {
        $lead = $this->empresa->leads()->find($leadId);
        if (!$lead) {
            return;
        }

        [, $kept] = $this->remove($this->empresa->leads()->whereKey($lead->id));
        $this->dispatch('toast', type: 'success', message: $kept
            ? __('Este lead já foi abordado ou pediu para não receber mensagens: fica como Descartado, para o número não ser abordado de novo.')
            : __('messages.lead_deleted'));
    }

    public function deleteAllLeads(): void
    {
        [$count, $kept] = $this->remove($this->empresa->leads());
        $this->resetPage();
        $this->dispatch('toast', type: 'success', message: $kept
            ? __(':count excluído(s). :kept já abordado(s) ou que pediram para não receber ficam como Descartado.', ['count' => $count, 'kept' => $kept])
            : __('messages.leads_deleted', ['count' => $count]));
    }

    /**
     * Deleting a lead takes its send history along, and with it what keeps a number from getting a
     * second first message: approached and opted-out leads stay, as discarded.
     *
     * @return array{int, int} deleted and kept
     */
    private function remove(HasMany $leads): array
    {
        $kept = (clone $leads)->where(fn ($q) => $q->whereNotNull('opted_out_at')
            ->orWhereHas('outreachAttempts')
            ->orWhereHas('outreachDrafts', fn ($drafts) => $drafts->where('status', 'sent')))->get();

        $outreach = app(OutreachService::class);
        $kept->each(fn (Lead $lead) => $outreach->setStatus($lead, 'descartado'));

        return [$leads->whereKeyNot($kept->modelKeys())->delete(), $kept->count()];
    }

    public function gerarAbordagem(int $leadId): void
    {
        $lead = $this->empresa->leads()->findOrFail($leadId);

        // Checked before the channel picker, so nobody picks a channel for an unreachable lead.
        try {
            app(OutreachService::class)->assertReachable($lead);
        } catch (OutreachException $e) {
            $this->dispatch('toast', type: 'error', message: __($e->messageKey()));
            return;
        }

        $channels = $this->empresa->whatsappChannels()->prospecting()->get();

        // A lead with a responsible number keeps it: no picker.
        if ($lead->canal_responsavel_id) {
            $this->pedirAbordagem($lead, null);
            return;
        }

        if ($channels->count() > 1) {
            $this->pendingLeadId = $leadId;
            $this->channels = $channels->map(fn ($c) => ['id' => $c->id, 'nome' => $c->nome, 'numero' => $c->numero])->toArray();
            $this->selectedChannelId = $channels->firstWhere('is_default', true)?->id ?? $channels->first()->id;
            $this->showSelectChannelModal = true;
            return;
        }

        // Without a channel the draft can still be sent from the user's own WhatsApp.
        $this->pedirAbordagem($lead, $channels->first());
    }

    public function confirmarCanal(): void
    {
        if (!$this->pendingLeadId || !$this->selectedChannelId) {
            return;
        }

        $channel = $this->empresa->whatsappChannels()->prospecting()->find($this->selectedChannelId);
        $lead = $this->empresa->leads()->find($this->pendingLeadId);
        if (!$channel || !$lead) {
            return;
        }

        $this->fecharSelectChannelModal();
        $this->pedirAbordagem($lead, $channel);
    }

    public function fecharSelectChannelModal(): void
    {
        $this->showSelectChannelModal = false;
        $this->pendingLeadId = null;
        $this->channels = [];
    }

    /** Re-evaluates the prospect leads with the current sales profile, in the background. */
    public function recalcularScores(): void
    {
        $count = app(LeadScoringService::class)->queueRescore($this->empresa);

        $this->dispatch('toast', ...match (true) {
            $count === null => ['type' => 'info', 'message' => __('messages.rescore_running')],
            $count === 0    => ['type' => 'info', 'message' => __('messages.rescore_nothing')],
            default         => ['type' => 'success', 'message' => __('messages.rescore_queued', ['count' => $count])],
        });
    }

    private function pedirAbordagem(Lead $lead, ?WhatsAppChannel $channel): void
    {
        try {
            app(OutreachService::class)->request($lead, $channel, manual: true);
        } catch (OutreachException $e) {
            $this->dispatch('toast', type: 'error', message: __($e->messageKey()));
            return;
        }

        $this->dispatch('outreach-requested');
        $this->dispatch('toast', type: 'success', message: __('messages.outreach_requested', ['nome' => $lead->nome]));
    }

    public function abrirAddModal(): void
    {
        $this->addNome     = '';
        $this->addTelefone = '';
        $this->reset('matchingLeadId', 'sharedPhone');
        $this->addStatus   = 'novo';
        $this->addCidade   = '';
        $this->addEndereco = '';
        $this->addWebsite  = '';
        $this->resetValidation();
        $this->showAddModal = true;
    }

    public function fecharAddModal(): void
    {
        $this->showAddModal = false;
    }

    public function updatedAddTelefone(): void
    {
        $this->reset('matchingLeadId', 'sharedPhone');
        $this->resetValidation('addTelefone');
        $phone = Phone::normalize($this->addTelefone, $this->empresa->country ?: 'BR');
        if ($phone) {
            $this->matchingLeadId = Lead::where('empresa_id', $this->empresa->id)
                ->where('telefone_e164', $phone)->value('id');
        }
    }

    public function salvarLead(): void
    {
        if ($this->addWebsite && !preg_match('/^https?:\/\//i', $this->addWebsite)) {
            $this->addWebsite = 'https://' . $this->addWebsite;
        }

        $this->validate([
            'addNome'     => 'required|string|max:255',
            'addTelefone' => 'required|string|max:20',
            'addStatus'   => 'required|in:' . implode(',', array_keys(Lead::STATUSES)),
            'addCidade'   => 'nullable|string|max:255',
            'addEndereco' => 'nullable|string|max:255',
            'addWebsite'  => 'nullable|url|max:255',
        ], [
            'addNome.required'     => __('messages.name_required'),
            'addTelefone.required' => __('messages.phone_required'),
            'addWebsite.url'       => __('messages.url_invalid'),
        ]);

        $phone = Phone::normalize($this->addTelefone, $this->empresa->country ?: 'BR');
        if (!$phone || preg_match('/[^\d\s()+.-]/u', $this->addTelefone)) {
            $this->addError('addTelefone', __('Informe um telefone válido com DDD.'));

            return;
        }

        $lock = Cache::lock('manual-lead:'.$this->empresa->id.':'.hash('sha256', $phone), 15);
        if (!$lock->get()) {
            $this->addError('addTelefone', __('Cadastro em andamento. Aguarde e tente novamente.'));

            return;
        }
        try {
            $matches = Lead::where('empresa_id', $this->empresa->id)
                ->where('telefone_e164', $phone)->get(['id', 'nome']);
            $name = mb_strtolower(trim($this->addNome));
            $same = $matches->first(fn ($lead) => mb_strtolower(trim($lead->nome)) === $name);
            if ($same || ($matches->isNotEmpty() && (!$this->sharedPhone || !$matches->contains($this->matchingLeadId)))) {
                $this->matchingLeadId = ($same ?? $matches->first())->id;
                $this->addError('addTelefone', $same ? __('Este contato já existe.') : __('Confira o contato que já usa este número.'));

                return;
            }

            Lead::create([
                'empresa_id' => $this->empresa->id,
                'nome' => trim($this->addNome),
                'telefone' => ltrim($phone, '+'),
                'telefone_e164' => $phone,
                'status' => $this->addStatus,
                'cidade' => $this->addCidade ?: null,
                'endereco' => $this->addEndereco ?: null,
                'website' => $this->addWebsite ?: null,
                'source' => 'manual',
            ]);
        } finally {
            $lock->release();
        }

        $this->showAddModal = false;
        $this->dispatch('toast', type: 'success', message: __('messages.lead_added'));
    }

    public function setGeoCenter(float $lat, float $lng, string $label = ''): void
    {
        validator(
            ['lat' => $lat, 'lng' => $lng],
            [
                'lat' => ['required', 'numeric', 'between:-90,90'],
                'lng' => ['required', 'numeric', 'between:-180,180'],
            ],
            [],
            ['lat' => 'latitude', 'lng' => 'longitude']
        )->validate();

        $this->geoLat = round($lat, 7);
        $this->geoLng = round($lng, 7);
        $this->geoLabel = trim($label) ?: number_format($this->geoLat, 5) . ', ' . number_format($this->geoLng, 5);
        $this->geoFilterEnabled = true;
        $this->resetPage();
    }

    public function resetGeoFilter(): void
    {
        $this->geoFilterEnabled = false;
        $this->geoLat = null;
        $this->geoLng = null;
        $this->geoLabel = '';
        $this->resetPage();
        $this->dispatch('leads-geo-reset');
    }

    public function render()
    {
        $query = $this->empresa->leads()
            ->with('primaryContact:id,lead_id,origem')
            ->when($this->search, fn ($q) => $q->whereLike('nome', '%' . $this->search . '%'))
            ->when(array_key_exists($this->filterStatus, Lead::STATUSES), fn ($q) => $q->where('status', $this->filterStatus))
            ->when(isset(self::ORIGENS[$this->filterSource]), fn ($q) => $q->whereIn('source', self::ORIGENS[$this->filterSource]))
            ->when($this->filterProspectingSearchId !== '', fn ($q) => $q->where('prospecting_search_id', (int) $this->filterProspectingSearchId))
            ->when($this->filterCnpj === 'ambiguo', fn ($q) => $q->where('cnpj_match_status', 'ambiguo'))
            ->when($this->missingPhone, fn ($q) => $q->whereNull('telefone_e164'))
            ->when($this->filterNearby, fn ($q) => $q->where('is_nearby', true))
            ->when($this->filterMinScore !== '', fn ($q) => $q->where('lead_score', '>=', (int) $this->filterMinScore));

        $geoActive = $this->geoFilterEnabled
            && $this->geoLat !== null
            && $this->geoLng !== null
            && $this->geoRadiusKm > 0;

        if ($geoActive) {
            $lat = (float) $this->geoLat;
            $lng = (float) $this->geoLng;
            $radius = (float) $this->geoRadiusKm;
            $geo = app(GeoService::class);
            $perPage = 20;
            $page = Paginator::resolveCurrentPage('page');

            // Distance in PHP, the same on SQLite and Postgres; the latitude band keeps the load small.
            $band = $radius / 110;
            $filtered = (clone $query)
                ->whereBetween('latitude', [$lat - $band, $lat + $band])
                ->whereNotNull('longitude')
                ->get()
                ->map(function ($lead) use ($geo, $lat, $lng) {
                    $dist = $geo->haversine($lat, $lng, (float) $lead->latitude, (float) $lead->longitude);
                    $lead->setAttribute('geo_distance_km', $dist);
                    return $lead;
                })
                ->filter(fn ($lead) => (float) $lead->geo_distance_km <= $radius)
                ->sort(function ($a, $b) {
                    $d = ($a->geo_distance_km <=> $b->geo_distance_km);
                    return $d !== 0 ? $d : ($b->lead_score <=> $a->lead_score);
                })
                ->values();

            $items = $filtered->slice(($page - 1) * $perPage, $perPage)->values();
            $leads = new LengthAwarePaginator(
                $items,
                $filtered->count(),
                $perPage,
                $page,
                ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page']
            );
        } else {
            $leads = (clone $query)
                ->orderByDesc('lead_score')
                ->paginate(20);
        }

        $leads->getCollection()->load(['openTasks' => fn ($tasks) => $tasks
            ->where('empresa_id', $this->empresa->id)->limit(1)]);

        $hasFilters = $this->search
            || $this->filterStatus
            || $this->filterSource
            || $this->filterProspectingSearchId !== ''
            || $this->missingPhone
            || $this->filterNearby
            || $this->filterCnpj !== ''
            || $this->filterMinScore !== ''
            || $this->geoFilterEnabled;

        return view('livewire.leads.leads-table', [
            'leads'         => $leads,
            'blockedPhones' => LeadQuality::blockedPhones($this->empresa->id),
            'hasFilters'    => $hasFilters,
            'pendingDrafts' => $this->empresa->outreachDrafts()->whereIn('status', ['generating', 'draft'])->count(),
        ]);
    }
}
