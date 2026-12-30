<?php

namespace App\Livewire\Prospecting;

use App\Jobs\FindInternetLeadsJob;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Services\Geo\GeocodingService;
use App\Services\Operations\KillSwitchService;
use App\Services\Places\PlacesDatabase;
use App\Services\Prospecting\LeadQuality;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ReceitaProspecting;
use App\Support\Endereco;
use App\Support\NomeNormalizer;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Prospecção as a funnel: 1 Perfil (who and where, pre-filled from Minha Empresa) → 2 Resultados
 * (live progress, map and list by score) → 3 Revisar abordagens (OutreachQueue) → 4 Acompanhar
 * (PipelineBoard). Past searches can be reopened or run again.
 */
class ProspectingWizard extends Component
{
    public const STEPS = ['perfil', 'resultados', 'abordagens', 'acompanhar'];

    /** Minimum Google rating options for the "Nota mín." filter. */
    public const RATINGS = ['3.5', '4', '4.5'];

    private const MAX_RESULTS = 60;

    /** "Selecionar top": how many of the best leads get ticked. */
    public const TOP = 20;

    /** Messages written per click (each is a paid AI call). */
    public const BULK_LIMIT = 30;

    private const HISTORY = 15;

    #[Locked]
    public Empresa $empresa;

    #[Url(as: 'passo')]
    public string $passo = 'perfil';

    /** Not #[Locked]: the URL sets it (and back/forward too). Every read goes through search(), scoped to the empresa. */
    #[Url(as: 'busca')]
    public ?int $searchId = null;

    // Passo 1 — perfil
    public bool $saveProfile = false;
    public string $descricaoEmpresa = '';

    /** @var list<string> */
    public array $tiposCliente = [];

    public string $onde = 'empresa';

    public string $localBusca = '';

    public ?float $customLat = null;

    public ?float $customLng = null;

    public string $customLocationLabel = '';

    public float $raioBuscaKm = 5;

    public string $fonte = 'mapas';

    public string $receitaUf = '';

    public string $receitaMunicipio = '';

    public string $receitaCnaes = '';

    public array $receitaPortes = [];

    public string $receitaAberturaDesde = '';

    public string $receitaAberturaAte = '';

    public function updatedFonte(): void
    {
        $this->resetValidation();
        if ($this->fonte === 'receita') {
            $this->soWhatsApp = false;
            $this->notaMin = '';
        }
    }

    // Filtros: chosen in step 1 with the search, applied (and changeable) in step 2.
    public bool $soWhatsApp = true;

    public bool $semSite = false;

    public string $notaMin = '';

    // Passo 2 — resultados
    /** @var list<int> lead ids in the order first shown: scores change while contacts are found, rows don't jump. */
    public array $ordem = [];

    /** @var list<int|string> */
    public array $selecionados = [];

    public function mount(): void
    {
        $this->descricaoEmpresa = (string) $this->empresa->descricao_empresa;
        $this->tiposCliente = self::splitTipos($this->empresa->tipo_cliente_alvo);
        $this->raioBuscaKm = (float) ($this->empresa->raio_atendimento ?: 5);
        $this->onde = $this->hasCompanyLocation() ? 'empresa' : 'outro';

        if (! in_array($this->passo, self::STEPS, true)) {
            $this->passo = 'perfil';
        }

        $search = $this->searchId ? $this->search() : null;
        if ($search) {
            $this->openSearch($search);
        } else {
            $this->searchId = null;
            if ($this->passo === 'resultados') {
                $this->passo = 'perfil';
            }
        }
    }

    public function getListeners(): array
    {
        return [
            "echo-private:empresa.{$this->empresa->id}.prospecting,.search.updated" => 'onSearchUpdated',
            'lead-updated' => '$refresh',
        ];
    }

    public function irPara(string $passo): void
    {
        if (! in_array($passo, self::STEPS, true) || ($passo === 'resultados' && ! $this->search())) {
            return;
        }

        $this->passo = $passo;
        if ($passo === 'resultados') {
            $this->pushMap();
        }
    }

    public function updatedPasso(string $passo): void
    {
        if (! in_array($passo, self::STEPS, true)) {
            $this->passo = 'perfil';
        }
    }

    public function updatedSearchId(): void
    {
        if ($search = $this->search()) {
            $this->openSearch($search);
        } else {
            $this->searchId = null;
        }
    }

    // ── Passo 1 ────────────────────────────────────────────────────────────

    #[On('prospecting-map:location')]
    public function setCustomLocation($lat = null, $lng = null, string $label = ''): void
    {
        if (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return;
        }

        $this->onde = 'outro';
        $this->customLat = (float) $lat;
        $this->customLng = (float) $lng;
        $this->customLocationLabel = mb_substr(trim($label) ?: number_format($this->customLat, 5).', '.number_format($this->customLng, 5), 0, 150);
        $this->localBusca = $this->customLocationLabel;
    }

    public function updatedLocalBusca(): void
    {
        // Typed something else: the point picked on the map no longer applies.
        if (trim($this->localBusca) !== $this->customLocationLabel) {
            $this->customLat = $this->customLng = null;
            $this->customLocationLabel = '';
        }
    }

    /** Enter on the place field: shows the point on the map, so it is checked before searching. */
    public function localizarNoMapa(): void
    {
        $this->resetErrorBag('localBusca');
        if (mb_strlen(trim($this->localBusca)) < 2) {
            return;
        }
        if (! $this->resolveCustomLocation()) {
            $this->addError('localBusca', __('messages.prospecting_place_not_found'));

            return;
        }

        $this->dispatch('prospecting-map:picked', lat: $this->customLat, lng: $this->customLng);
    }

    public function buscar(): void
    {
        $this->tiposCliente = self::cleanTipos($this->tiposCliente);
        $registry = $this->fonte === 'receita';

        $this->validate([
            'fonte' => 'required|in:mapas,receita',
            'descricaoEmpresa' => 'required|string|min:10|max:2000',
            'tiposCliente' => 'required|array|min:1|max:10',
            'tiposCliente.*' => 'string|min:2|max:80',
            'onde' => 'required|in:empresa,outro',
            'localBusca' => $registry ? 'nullable|string|max:150' : 'required_if:onde,outro|nullable|string|min:2|max:150',
            'raioBuscaKm' => 'required|numeric|min:1',
            'notaMin' => 'nullable|in:'.implode(',', self::RATINGS),
        ], [
            'descricaoEmpresa.required' => __('messages.prospecting_describe_required'),
            'descricaoEmpresa.min' => __('messages.prospecting_describe_required'),
            'tiposCliente.required' => __('messages.prospecting_customer_required'),
            'tiposCliente.min' => __('messages.prospecting_customer_required'),
            'localBusca.required_if' => __('messages.prospecting_place_required'),
        ]);

        if ($registry) {
            $this->validate([
                'receitaUf' => ['required', 'regex:/^[A-Z]{2}$/'],
                'receitaMunicipio' => 'required|string|min:2|max:100',
                'receitaCnaes' => ['required', 'string', 'max:250', 'regex:/^\s*\d{4}[-]?\d[\/]?\d{2}(?:[\s,;]+\d{4}[-]?\d[\/]?\d{2})*\s*$/'],
                'receitaPortes' => 'array|max:4', 'receitaPortes.*' => 'in:MEI,ME,EPP,DEMAIS',
                'receitaAberturaDesde' => 'nullable|date_format:Y-m-d',
                'receitaAberturaAte' => 'nullable|date_format:Y-m-d'.($this->receitaAberturaDesde !== '' ? '|after_or_equal:receitaAberturaDesde' : ''),
            ]);
            if (count(preg_split('/[\s,;]+/', trim($this->receitaCnaes), -1, PREG_SPLIT_NO_EMPTY)) > 20) {
                $this->addError('receitaCnaes', __('prospecting.cnaes_hint'));

                return;
            }
            $coverage = app(ReceitaProspecting::class)->coverage();
            if (($this->empresa->country ?: 'BR') !== 'BR' || ! $coverage['available'] || ! in_array($this->receitaUf, $coverage['states'], true)) {
                $this->addError('receitaUf', __('prospecting.receita_no_coverage'));

                return;
            }
        }

        if (! $registry && $this->onde === 'empresa' && ! $this->hasCompanyLocation()) {
            $this->addError('onde', __('messages.prospecting_company_address_missing'));

            return;
        }

        if (! $registry && $this->onde === 'outro' && ! $this->resolveCustomLocation()) {
            $this->addError('localBusca', __('messages.prospecting_place_not_found'));

            return;
        }

        // The ICP lives in Minha Empresa → Vendas; a search only fills it the first time.
        if ($this->saveProfile) {
            $this->validate(['descricaoEmpresa' => 'max:1000']);
        }
        $this->empresa->update(array_filter([
            'descricao_empresa' => !$this->saveProfile && $this->empresa->descricao_empresa ? null : $this->descricaoEmpresa,
            'tipo_cliente_alvo' => !$this->saveProfile && $this->empresa->tipo_cliente_alvo ? null : implode(', ', $this->tiposCliente),
        ]));

        $this->saveProfile = false;
        $custom = $this->onde === 'outro';

        $this->start(ProspectingSearch::create([
            'empresa_id' => $this->empresa->id,
            'descricao_empresa' => $this->descricaoEmpresa,
            'tipo_cliente' => implode(', ', $this->tiposCliente),
            'latitude' => $registry ? null : ($custom ? $this->customLat : (float) $this->empresa->latitude),
            'longitude' => $registry ? null : ($custom ? $this->customLng : (float) $this->empresa->longitude),
            'radius_km' => $this->raioBuscaKm,
            'local_label' => $registry ? trim($this->receitaMunicipio).' - '.$this->receitaUf : ($custom ? $this->customLocationLabel : null),
            'filtros' => $this->filtros(),
            'keywords' => [],
            'status' => 'queued',
        ]));
    }

    /** "Buscar de novo": same customer, place, radius and filters, as a new search (new Google results). */
    public function buscarDeNovo(int $searchId): void
    {
        $old = $this->empresa->prospectingSearches()->find($searchId);
        if (! $old) {
            return;
        }

        $filtros = $old->filtros ?? [];
        unset($filtros['piloto']);

        $this->start($old->replicate(['keywords', 'status', 'stage', 'progress', 'results_count', 'error'])->fill([
            'filtros' => $filtros,
            'keywords' => [],
            'status' => 'queued',
        ]));
    }

    public function abrirBusca(int $searchId): void
    {
        if ($search = $this->empresa->prospectingSearches()->find($searchId)) {
            $this->openSearch($search);
            $this->passo = 'resultados';
            $this->pushMap();
        }
    }

    // ── Passo 2 ────────────────────────────────────────────────────────────

    /** Polling fallback and Reverb/Pusher event: the search moved on. */
    public function onSearchUpdated(array $payload = []): void
    {
        if (isset($payload['id']) && (int) $payload['id'] !== $this->searchId) {
            return;
        }

        $this->syncResults();
    }

    public function atualizar(): void
    {
        $this->syncResults();
    }

    public function ordenarPorScore(): void
    {
        if ($search = $this->search()) {
            $this->ordem = $this->rankedIds($search);
            $this->pushMap();
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['soWhatsApp', 'semSite', 'notaMin'], true)) {
            if ($this->fonte === 'receita' || ! in_array($this->notaMin, ['', ...self::RATINGS], true)) {
                $this->notaMin = '';
            }
            $this->pushMap();
        }
    }

    public function selecionarTop(): void
    {
        $this->selecionados = $this->visibleLeads()
            ->filter(fn (Lead $lead) => self::approachable($lead))
            ->take(self::TOP)
            ->pluck('id')
            ->all();
    }

    public function limparSelecao(): void
    {
        $this->selecionados = [];
    }

    /** Writes the first message of each ticked lead in the background and opens the review queue. */
    public function gerarAbordagens(): void
    {
        if (count($this->selecionados) > self::BULK_LIMIT) {
            $this->dispatch('toast', type: 'error', message: __('messages.bulk_outreach_limit', ['max' => self::BULK_LIMIT]));

            return;
        }

        $leads = $this->empresa->leads()->whereKey(array_map('intval', $this->selecionados))->get();

        $outreach = app(OutreachService::class);
        $queued = 0;
        $skipped = 0;

        foreach ($leads as $lead) {
            // A first message only to who wasn't approached yet; the others are in the pipeline.
            if ($lead->status !== 'novo') {
                $skipped++;

                continue;
            }

            try {
                $outreach->request($lead, manual: true);
                $queued++;
            } catch (OutreachException) {
                $skipped++;
            }
        }

        $this->selecionados = [];

        if ($queued === 0) {
            $this->dispatch('toast', type: 'error', message: __('messages.bulk_outreach_none'));

            return;
        }

        $message = trans_choice('messages.bulk_outreach_queued', $queued, ['count' => $queued]);
        if ($skipped > 0) {
            $message .= ' '.trans_choice('messages.bulk_outreach_skipped', $skipped, ['count' => $skipped]);
        }

        $this->dispatch('toast', type: 'success', message: $message);
        $this->passo = 'abordagens';
    }

    // ── Internals ──────────────────────────────────────────────────────────

    private function start(ProspectingSearch $search): void
    {
        $search->save();

        $this->searchId = $search->id;
        $this->ordem = [];
        $this->selecionados = [];
        $this->applyFilters($search);
        $this->passo = 'resultados';

        $custom = $search->local_label !== null;

        FindInternetLeadsJob::dispatch(
            $search->id,
            self::MAX_RESULTS,
            $custom ? $search->latitude : null,
            $custom ? $search->longitude : null,
            (string) $search->local_label,
        );

        $this->syncResults();
    }

    private function openSearch(ProspectingSearch $search): void
    {
        $this->searchId = $search->id;
        $this->selecionados = [];
        $this->applyFilters($search);
        $this->ordem = $search->status === 'done' ? $this->rankedIds($search) : [];
    }

    /** Loads the list once the results exist, and refreshes the map while scores and contacts change. */
    private function syncResults(): void
    {
        $search = $this->search();
        if (! $search) {
            return;
        }

        if ($search->status === 'done' && $this->ordem === []) {
            $this->ordem = $this->rankedIds($search);
        }

        $this->pushMap();
    }

    /** @return list<int> */
    private function rankedIds(ProspectingSearch $search): array
    {
        return $this->empresa->leads()
            ->where('prospecting_search_id', $search->id)
            ->orderByDesc('lead_score')
            ->orderBy('id')
            ->limit(self::MAX_RESULTS + 20)
            ->pluck('id')
            ->all();
    }

    private function applyFilters(ProspectingSearch $search): void
    {
        $filtros = $search->filtros ?? [];
        $this->fonte = ($filtros['fonte'] ?? null) === 'receita' ? 'receita' : 'mapas';
        $this->receitaUf = $filtros['uf'] ?? '';
        $this->receitaMunicipio = $filtros['municipio'] ?? '';
        $this->receitaCnaes = implode(', ', $filtros['cnaes'] ?? []);
        $this->receitaPortes = $filtros['portes'] ?? [];
        $this->receitaAberturaDesde = $filtros['abertura_desde'] ?? '';
        $this->receitaAberturaAte = $filtros['abertura_ate'] ?? '';
        $this->soWhatsApp = (bool) ($filtros['so_whatsapp'] ?? false);
        $this->semSite = (bool) ($filtros['sem_site'] ?? false);
        $rating = (string) ($filtros['nota_min'] ?? '');
        $this->notaMin = $this->fonte === 'mapas' && in_array($rating, self::RATINGS, true) ? $rating : '';
    }

    private function filtros(): array
    {
        $registry = $this->fonte === 'receita' ? [
            'fonte' => 'receita', 'uf' => $this->receitaUf, 'municipio' => trim($this->receitaMunicipio),
            'cnaes' => array_values(array_unique(array_map(fn ($code) => preg_replace('/\D/', '', $code),
                preg_split('/[\s,;]+/', trim($this->receitaCnaes), -1, PREG_SPLIT_NO_EMPTY)))),
            'portes' => $this->receitaPortes,
            'abertura_desde' => $this->receitaAberturaDesde ?: null,
            'abertura_ate' => $this->receitaAberturaAte ?: null,
        ] : [];

        return $registry + [
            'so_whatsapp' => $this->soWhatsApp,
            'sem_site' => $this->semSite,
            'nota_min' => $this->notaMin !== '' ? $this->notaMin : null,
        ];
    }

    private function search(): ?ProspectingSearch
    {
        return $this->searchId ? $this->empresa->prospectingSearches()->find($this->searchId) : null;
    }

    private function hasCompanyLocation(): bool
    {
        return $this->empresa->latitude && $this->empresa->longitude;
    }

    /** A place typed by hand: a city by that name, else the street or district near the empresa. A point picked on the map is used as is. */
    private function resolveCustomLocation(): bool
    {
        $typed = trim($this->localBusca);
        if ($this->customLat !== null && $this->customLng !== null && $typed === trim($this->customLocationLabel)) {
            return true;
        }

        $hit = $this->geocodeCity($typed) ?? $this->geocodeNearCompany($typed);
        if (! $hit) {
            return false;
        }

        $this->customLat = (float) $hit['lat'];
        $this->customLng = (float) $hit['lng'];
        $this->customLocationLabel = mb_substr((string) ($hit['display_name'] ?? $typed), 0, 150);
        $this->localBusca = $this->customLocationLabel;

        return true;
    }

    /** "Maringá" or "Maringá, PR": the city itself, never a street of that name next door. */
    private function geocodeCity(string $typed): ?array
    {
        $parts = preg_split('~\s*(?:,|/|\s-\s)\s*~', $typed);
        if (count($parts) > 2 || (count($parts) === 2 && Endereco::uf($parts[1]) === null)) {
            return null;
        }

        $hit = app(GeocodingService::class)->geocode($typed, onlyCities: true);

        return $hit && NomeNormalizer::lugar((string) ($hit['name'] ?? '')) === NomeNormalizer::lugar($parts[0]) ? $hit : null;
    }

    private function geocodeNearCompany(string $typed): ?array
    {
        if ($this->hasCompanyLocation()) {
            return app(GeocodingService::class)->geocode($typed, near: [
                'lat' => (float) $this->empresa->latitude,
                'lng' => (float) $this->empresa->longitude,
            ]);
        }

        // No coordinates to lean on: the city's name narrows it.
        $city = trim((string) $this->empresa->cidade);
        if ($city !== '' && ! str_contains(mb_strtolower($typed), mb_strtolower($city))) {
            $typed .= ' '.$city;
        }

        return app(GeocodingService::class)->geocode($typed);
    }

    /** The search's leads in list order, after the filters. */
    private function visibleLeads(): Collection
    {
        if ($this->ordem === []) {
            return collect();
        }

        $position = array_flip($this->ordem);

        return $this->empresa->leads()
            ->whereKey($this->ordem)
            ->with('primaryContact:id,lead_id,origem')
            ->get()
            ->filter(fn (Lead $lead) => $this->passesFilters($lead))
            ->sortBy(fn (Lead $lead) => $position[$lead->id] ?? PHP_INT_MAX)
            ->values();
    }

    private function passesFilters(Lead $lead): bool
    {
        if ($this->soWhatsApp && ! self::probableWhatsApp($lead)) {
            return false;
        }

        if ($this->semSite && trim((string) $lead->website) !== '') {
            return false;
        }

        if ($this->notaMin !== '' && (float) ($lead->ai_insights['rating'] ?? 0) < (float) $this->notaMin) {
            return false;
        }

        return true;
    }

    /** A lead whose contacts are still being looked up stays listed until it's done (landlines may turn up a WhatsApp). */
    public static function probableWhatsApp(Lead $lead): bool
    {
        return in_array($lead->enrichment_status, ['pending', 'running'], true) || $lead->hasProbableWhatsApp();
    }

    private static function approachable(Lead $lead): bool
    {
        return $lead->status === 'novo' && $lead->telefone_e164 !== null && ! $lead->isOptedOut();
    }

    /** Markers for the results map, after a change the list shows too. */
    private function pushMap(): void
    {
        $search = $this->search();
        if (! $search || $search->latitude === null || $search->longitude === null) {
            return;
        }

        $this->dispatch('prospecting-map:results',
            center: ['lat' => $search->latitude, 'lng' => $search->longitude],
            radiusKm: $search->radius_km,
            markers: self::markers($this->visibleLeads()),
        );
    }

    /** Only what the map needs, never the whole lead. */
    private static function markers(Collection $leads): array
    {
        return $leads
            ->filter(fn (Lead $lead) => $lead->latitude && $lead->longitude)
            ->map(fn (Lead $lead) => [
                'id' => $lead->id,
                'nome' => $lead->nome,
                'lat' => $lead->latitude,
                'lng' => $lead->longitude,
                'score' => (int) $lead->lead_score,
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private static function splitTipos(?string $text): array
    {
        return self::cleanTipos(preg_split('/[,;\n]+/', (string) $text) ?: []);
    }

    /** @return list<string> */
    private static function cleanTipos(array $tipos): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($tipo) => trim((string) $tipo),
            $tipos,
        ), fn (string $tipo) => $tipo !== '')));
    }

    public function render()
    {
        $search = $this->search();
        $leads = $this->passo === 'resultados' ? $this->visibleLeads() : collect();

        return view('livewire.prospecting.prospecting-wizard', [
            'search' => $search,
            'leads' => $leads,
            'blockedPhones' => LeadQuality::blockedPhones($this->empresa->id),
            'markers' => self::markers($leads),
            'totalLeads' => count($this->ordem),
            'history' => $this->empresa->prospectingSearches()->latest('id')->limit(self::HISTORY)->get(),
            'pendingDrafts' => $this->empresa->outreachDrafts()->whereIn('status', ['generating', 'draft'])->count(),
            'enrichment' => $search?->stage === 'enriching' ? $search->enrichmentProgress() : null,
            'placesLimited' => config('places.provider') === 'mapbox',
            'receitaCoverage' => app(ReceitaProspecting::class)->coverage(),
            'mapCoverage' => $this->mapCoverage(),
            'automationPaused' => ! app(KillSwitchService::class)->permitsAutomation($this->empresa, KillSwitchService::SCOPE_PROSPECTING),
        ]);
    }

    private function mapCoverage(): ?string
    {
        if (config('places.provider') !== 'overture') {
            return null;
        }
        try {
            return app(PlacesDatabase::class)->meta('area') ?: __('prospecting.coverage_unavailable');
        } catch (\Throwable) {
            return __('prospecting.coverage_unavailable');
        }
    }
}
