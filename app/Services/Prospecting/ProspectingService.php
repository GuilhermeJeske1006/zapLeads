<?php

namespace App\Services\Prospecting;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Services\AIService;
use App\Services\Costs\UsageMeter;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Geo\Distance;
use App\Services\Geo\GeocodingService;
use App\Services\Places\PlacesDatabase;
use App\Services\Prospecting\Providers\CategorySearchProvider;
use App\Services\Prospecting\Providers\GooglePlacesProvider;
use App\Services\Prospecting\Providers\MapboxPlacesProvider;
use App\Services\Prospecting\Providers\OvertureProvider;
use App\Services\Prospecting\Providers\PlacesProviderException;
use App\Services\Prospecting\Providers\PlacesProviderInterface;
use App\Services\Scoring\LeadScoringService;
use App\Support\Endereco;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;

class ProspectingService
{
    /** Pages per search term. Google Text Search serves at most 3 (60 places). */
    private const MAX_PAGES = 3;

    /** Pages per term when skipping known places on the local copy, where paging costs nothing. */
    private const MAX_PAGES_NEW_ONLY = 25;

    private PlacesProviderInterface $places;

    private bool $placesEnabled = false;

    public function __construct(
        private readonly AIService $ai,
        private readonly GeocodingService $geo,
        private readonly LeadEnrichmentService $enrichment,
        private readonly LeadScoringService $scoring,
        private readonly UsageMeter $meter,
        PlacesDatabase $database,
    ) {
        $googleKey = (string) config('services.google_places.key');
        $mapboxToken = (string) config('services.mapbox.token');

        // Chosen explicitly: a missing local copy never falls back to a paid provider.
        [$this->places, $this->placesEnabled] = match ((string) config('places.provider')) {
            'google' => [new GooglePlacesProvider($googleKey), $googleKey !== ''],
            'mapbox' => [new MapboxPlacesProvider($mapboxToken), $mapboxToken !== ''],
            default => [new OvertureProvider($database), $database->exists()],
        };
    }

    /**
     * Runs a search created (status "queued") before the job was dispatched, so the UI can follow
     * it by id. A job retry runs the same search again instead of creating another one.
     */
    public function run(ProspectingSearch $search, int $maxResults = 60, ?float $customLat = null, ?float $customLng = null, string $customLocationLabel = ''): ProspectingSearch
    {
        // Keywords, Places pages and ranking are charged to the search (prospecting_searches.custos).
        return $this->meter->within(
            ['empresa_id' => $search->empresa_id, 'prospecting_search_id' => $search->id, 'origem' => 'busca', 'manual' => $search->isManual()],
            fn () => $this->runSearch($search, $maxResults, $customLat, $customLng, $customLocationLabel),
        );
    }

    private function runSearch(ProspectingSearch $search, int $maxResults, ?float $customLat, ?float $customLng, string $customLocationLabel): ProspectingSearch
    {
        $empresa = $search->empresa;
        $radiusKm = (float) $search->radius_km;

        if (($search->filtros['fonte'] ?? null) === 'receita') {
            $search->update(['status' => 'running']);
            $search->advance('searching');
            try {
                $leads = app(ReceitaProspecting::class)->discover($search, $maxResults)->all();

                return $this->completeSearch($search, $leads);
            } catch (\Throwable $e) {
                Log::warning('Registry prospecting failed', ['search_id' => $search->id, 'exception' => $e::class]);
                $key = in_array($e->getMessage(), ['prospecting.receita_brazil_only', 'prospecting.receita_no_coverage', 'prospecting.receita_unavailable'], true)
                    ? $e->getMessage() : 'prospecting.receita_search_failed';

                return $this->fail($search, $key);
            }
        }

        if (! $this->placesEnabled) {
            return $this->fail($search, $this->places instanceof CategorySearchProvider
                ? 'messages.search_error_places_not_imported'
                : 'messages.search_error_no_provider');
        }

        if ($customLat !== null && $customLng !== null) {
            $coords = ['lat' => $customLat, 'lng' => $customLng];
            $searchCity = $this->locationLabelToCity($customLocationLabel);
        } else {
            $coords = $this->ensureStoreCoords($empresa);
            if (! $coords) {
                return $this->fail($search, 'messages.search_error_no_address');
            }
            $searchCity = $empresa->cidade;
        }

        $search->update(['status' => 'running', 'latitude' => $coords['lat'], 'longitude' => $coords['lng']]);
        $search->advance('keywords');

        if ($this->places instanceof CategorySearchProvider) {
            // Before the AI call: nothing is spent on an area the local copy doesn't have.
            $categories = $this->places->categoriesNear($coords['lat'], $coords['lng'], self::meters($radiusKm));
            if ($categories === []) {
                return $this->fail($search, 'messages.search_error_places_no_coverage');
            }
            $keywords = $this->categoryTerms($search, $categories);
        } else {
            $keywords = $this->ai->gerarKeywordsProspeccao($search->descricao_empresa, $search->tipo_cliente, $empresa->segmentos_excluidos);
            if (empty($keywords)) {
                $keywords = $this->fallbackKeywords($search->tipo_cliente);
            }
        }

        $search->update(['keywords' => $keywords]);
        $search->advance('searching', ['keywords' => count($keywords)]);

        try {
            $collected = $this->collectPlaces($keywords, $coords, $radiusKm, $maxResults, $this->knownPlaces($search), $empresa->country ?? 'BR');

            Log::debug('ProspectingService collected places', ['count' => count($collected), 'empresa_id' => $empresa->id]);

            $leads = [];
            foreach ($collected as $p) {
                try {
                    $lead = $this->upsertLeadFromPlace($empresa, $search, $p, $radiusKm, $coords, $searchCity);
                    if ($lead) {
                        // Two places can be one lead (same number).
                        $leads[$lead->id] = $lead;
                    }
                } catch (\Throwable $e) {
                    Log::warning('ProspectingService upsertLeadFromPlace failed', [
                        'place_name' => $p['name'] ?? '?',
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $leads = array_values($leads);

            Log::debug('ProspectingService leads upserted', ['count' => count($leads), 'empresa_id' => $empresa->id]);

            return $this->completeSearch($search, $leads);
        } catch (PlacesProviderException $e) {
            // Without this the search would end "done" with 0 results and no hint why.
            Log::error('ProspectingService places provider failed', ['empresa_id' => $empresa->id, 'provider' => $this->places->name(), 'error' => $e->getMessage()]);

            return $this->fail($search, $e->refused() ? 'messages.search_error_places_denied' : 'messages.search_failed_generic');
        } catch (\Throwable $e) {
            Log::error('ProspectingService run failed', ['empresa_id' => $empresa->id, 'error' => $e->getMessage()]);

            return $this->fail($search, 'messages.search_failed_generic');
        }
    }

    private function completeSearch(ProspectingSearch $search, array $leads): ProspectingSearch
    {
        $empresa = $search->empresa;
        // Fit and pain from the AI, then lead_score. If the AI fails, leads are still scored by
        // contact and distance (and keep the fit an earlier search found).
        $search->advance('ranking', ['empresas' => count($leads)]);
        $this->scoring->evaluate($empresa, $leads);

        // Contacts, decision maker and context for the best-fit leads, in the background (stage
        // "enriching"). Queued before "done" so the results the screen loads already show them as pending.
        $this->enrichment->queueSearch($search);

        $search = $search->fresh();
        $search->update([
            'status' => 'done',
            'results_count' => count($leads),
        ]);
        $search->broadcastProgress();

        return $search;
    }

    /** $error is a translation key: the screen shows it in the user's language. */
    private function fail(ProspectingSearch $search, string $error): ProspectingSearch
    {
        $search->update(['status' => 'failed', 'error' => $error]);
        $search->refreshCosts();
        $search->broadcastProgress();

        return $search;
    }

    /**
     * Up to $maxResults places inside the radius, taken in turns from each keyword's results so the
     * first keywords don't crowd out the others. Keywords with more results are paged in later rounds.
     */
    private function collectPlaces(array $keywords, array $center, float $radiusKm, int $maxResults, ?array $known = null, string $country = 'BR'): array
    {
        $radiusMeters = self::meters($radiusKm);
        $pageTokens = array_fill_keys($keywords, null);
        $collected = [];
        $phones = $known['phones'] ?? [];
        $maxPages = $known !== null && $this->places instanceof CategorySearchProvider ? self::MAX_PAGES_NEW_ONLY : self::MAX_PAGES;
        $unavailable = null;

        for ($round = 0; $round < $maxPages && $pageTokens && count($collected) < $maxResults; $round++) {
            $pages = [];

            foreach ($pageTokens as $keyword => $token) {
                try {
                    $page = $this->places->nearbySearch($center['lat'], $center['lng'], $radiusMeters, (string) $keyword, $token);
                } catch (PlacesProviderException $e) {
                    if ($e->refused()) {
                        throw $e;
                    }
                    // The other keywords may still answer.
                    $unavailable = $e;
                    unset($pageTokens[$keyword]);

                    continue;
                }
                $pages[] = $page['places'];

                if ($page['next_page_token']) {
                    $pageTokens[$keyword] = $page['next_page_token'];
                } else {
                    unset($pageTokens[$keyword]);
                }
            }

            foreach ($this->interleave($pages) as $place) {
                $externalId = (string) ($place['external_id'] ?? '');
                if ($externalId === '' || isset($collected[$externalId]) || isset($known['ids'][$externalId])) {
                    continue;
                }

                // The provider searches a rectangle; its corners are outside the radius.
                if (Distance::haversineKm($center['lat'], $center['lng'], (float) $place['lat'], (float) $place['lng']) > $radiusKm) {
                    continue;
                }

                // The same number listed twice is one conversation.
                $phone = Phone::canonical($place['phone'] ?? null, $country);
                if ($phone !== null && isset($phones[$phone])) {
                    continue;
                }
                if ($phone !== null) {
                    $phones[$phone] = true;
                }

                $collected[$externalId] = $place;

                if (count($collected) >= $maxResults) {
                    break;
                }
            }
        }

        // Nothing because the provider failed is not "there is nothing there".
        if ($collected === [] && $unavailable !== null) {
            throw $unavailable;
        }

        return array_values($collected);
    }

    /**
     * For a search that only wants businesses the empresa doesn't have yet (the autopilot's): the
     * places and numbers it has. Null for a user's search, which shows everything around.
     *
     * @return array{ids: array<string, true>, phones: array<string, true>}|null
     */
    private function knownPlaces(ProspectingSearch $search): ?array
    {
        if (empty($search->filtros['apenas_novos'])) {
            return null;
        }

        $leads = Lead::where('empresa_id', $search->empresa_id)
            // A job retry must find again what its own first attempt saved.
            ->where(fn ($q) => $q->whereNull('prospecting_search_id')->orWhere('prospecting_search_id', '!=', $search->id));

        return [
            'ids' => array_fill_keys((clone $leads)->where('external_source', $this->places->name())->pluck('external_id')->filter()->all(), true),
            'phones' => array_fill_keys((clone $leads)->pluck('telefone_e164')->filter()->all(), true),
        ];
    }

    /** [[a1, a2, a3], [b1]] → [a1, b1, a2, a3] */
    private function interleave(array $lists): array
    {
        $out = [];
        $longest = max([0, ...array_map('count', $lists)]);

        for ($i = 0; $i < $longest; $i++) {
            foreach ($lists as $list) {
                if (isset($list[$i])) {
                    $out[] = $list[$i];
                }
            }
        }

        return $out;
    }

    private function upsertLeadFromPlace(Empresa $empresa, ProspectingSearch $search, array $place, float $radiusKm, array $center, ?string $searchCity = null): ?Lead
    {
        $lat = (float) ($place['lat'] ?? 0);
        $lng = (float) ($place['lng'] ?? 0);
        if (! $lat || ! $lng) {
            return null;
        }

        $distKm = Distance::haversineKm($center['lat'], $center['lng'], $lat, $lng);
        $isNearby = $distKm <= $radiusKm;

        $source = $this->places->name();
        $externalId = (string) ($place['external_id'] ?? '');
        $lead = Lead::query()
            ->where('empresa_id', $empresa->id)
            ->where('external_source', $source)
            ->where('external_id', $externalId)
            ->first();

        // Postgres refuses what doesn't fit the column, and the business would be lost.
        $phone = (string) ($place['phone'] ?? '');
        if (mb_strlen($phone) > 20) {
            $phone = Phone::canonical($phone, $empresa->country ?? 'BR') ?? mb_substr($phone, 0, 20);
        }

        $payload = [
            'prospecting_search_id' => $search->id,
            'nome' => mb_substr((string) ($place['name'] ?? '—'), 0, 255),
            'telefone' => $phone,
            'source' => 'internet',
            'external_source' => $source,
            'external_id' => $externalId,
            'latitude' => $lat,
            'longitude' => $lng,
            'cidade' => $searchCity,
            'endereco' => isset($place['address']) ? mb_substr($place['address'], 0, 255) : null,
            'website' => isset($place['website']) ? mb_substr($place['website'], 0, 255) : null,
            'distancia_km' => round($distKm, 2),
            'is_nearby' => $isNearby,
        ];

        $placeInsights = [
            'rating' => $place['rating'] ?? null,
            'user_ratings_total' => $place['user_ratings_total'] ?? null,
            'types' => $place['types'] ?? null,
        ];

        // Known by its number from another provider or typed by hand: the same business, not a new
        // lead (it may be in conversation, discarded or opted out).
        if (! $lead && ($e164 = Phone::canonical($payload['telefone'], $empresa->country ?? 'BR'))) {
            $known = Lead::query()
                ->where('empresa_id', $empresa->id)
                ->where('telefone_e164', $e164)
                ->whereIn('source', ['internet', 'manual'])
                ->orderBy('id')
                ->first();

            if ($known) {
                $known->update(['prospecting_search_id' => $search->id, 'distancia_km' => $payload['distancia_km'], 'is_nearby' => $isNearby]);

                return $known->fresh();
            }
        }

        if ($lead) {
            // Refreshes the place data but keeps what was learned about the lead (AI insights, and the
            // primary contact chosen by enrichment, which may not be Google's number). A number that
            // was drafted for or written to stays, and a place without one erases nothing.
            if ($lead->enriched_at || $phone === '' || ($lead->telefone_e164
                && (LeadQuality::messaged($lead) || $lead->outreachDrafts()->exists()))) {
                unset($payload['telefone']);
            }
            $lead->update($payload + ['ai_insights' => array_merge($lead->ai_insights ?? [], $placeInsights)]);

            return $lead->fresh();
        }

        return Lead::create($payload + [
            'empresa_id' => $empresa->id,
            'ai_insights' => $placeInsights,
        ]);
    }

    /**
     * Search terms for a category provider: the categories and name words the AI picks; without
     * an answer, the words of the ideal customer as name words.
     *
     * @param  array<string, int>  $categories
     * @return list<string>
     */
    private function categoryTerms(ProspectingSearch $search, array $categories): array
    {
        $chosen = $this->ai->escolherCategoriasLocais($search->descricao_empresa, $search->tipo_cliente, $search->empresa->segmentos_excluidos, $categories);
        $nomes = $chosen['nomes'];

        if ($chosen['categorias'] === [] && $nomes === []) {
            // "Pizzarias" must find "Pizzaria do Zé".
            $nomes = array_map(fn (string $termo) => preg_replace('/s$/iu', '', $termo), $this->fallbackKeywords($search->tipo_cliente));
        }

        // All name words in one term: they catch miscategorized places without taking turns from the categories.
        return $nomes === []
            ? $chosen['categorias']
            : [...$chosen['categorias'], CategorySearchProvider::NOME.implode(CategorySearchProvider::OU, $nomes)];
    }

    private static function meters(float $radiusKm): int
    {
        // A radius beyond Earth's circumference already covers every possible location.
        return (int) round(min(40_100, max(1, $radiusKm)) * 1000);
    }

    private function ensureStoreCoords(Empresa $empresa): ?array
    {
        if ($empresa->latitude && $empresa->longitude) {
            return ['lat' => (float) $empresa->latitude, 'lng' => (float) $empresa->longitude];
        }

        $query = trim(($empresa->endereco ?? '').' '.($empresa->cidade ?? ''));
        $hit = $this->geo->geocode($query);
        if (! $hit) {
            return null;
        }

        $empresa->update([
            'latitude' => $hit['lat'],
            'longitude' => $hit['lng'],
            'cidade' => $empresa->cidade ?: ($hit['city'] ?? null),
        ]);

        return ['lat' => (float) $hit['lat'], 'lng' => (float) $hit['lng']];
    }

    private function fallbackKeywords(string $tipoCliente): array
    {
        $tipoCliente = trim($tipoCliente);
        if ($tipoCliente === '') {
            return ['lojas', 'empresas', 'serviços'];
        }

        return array_values(array_filter(array_map('trim', preg_split('/[,;\n]/', $tipoCliente) ?: [])));
    }

    /** "Maringá, Paraná, Brasil", "Rua X, Cidade - UF, 52190, Brasil" or "Cidade/UF" → the city; null when the label names none. */
    private function locationLabelToCity(string $label): ?string
    {
        $label = preg_replace('~\s*/\s*([A-Za-z]{2})\b~', ' - $1', $label);

        $parts = array_values(array_filter(
            // Mapbox puts the postal code beside the state ("Paraná 87013") or on its own.
            array_map(fn (string $part) => trim(preg_replace('/\b\d{5}(-?\d{3})?\b/', '', $part)), explode(',', $label)),
            fn (string $part) => ! in_array(mb_strtolower($part), ['', 'brasil', 'brazil'], true),
        ));

        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $city = Endereco::parse($parts[$i])->municipio;
            if ($city === null && $i > 0 && Endereco::uf($parts[$i]) !== null) {
                $city = $parts[$i - 1];
            }
            if ($city !== null) {
                return mb_substr($city, 0, 100);
            }
        }

        return null;
    }
}
