<?php

namespace App\Services\Enrichment;

use App\Jobs\EnrichLeadJob;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Services\Costs\UsageMeter;
use App\Services\Enrichment\Steps\CnpjMatchStep;
use App\Services\Enrichment\Steps\CnpjStep;
use App\Services\Enrichment\Steps\ContactResolverStep;
use App\Services\Enrichment\Steps\GooglePlaceDetailsStep;
use App\Services\Enrichment\Steps\LineTypeStep;
use App\Services\Enrichment\Steps\WebResearchStep;
use App\Services\Enrichment\Steps\WebsiteScrapeStep;
use App\Services\Enrichment\Steps\WhatsAppCheckStep;
use App\Services\Scoring\LeadScoringService;
use App\Support\Phone;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

/**
 * Finds the best WhatsApp for a lead, who decides there, and context to personalize the message,
 * by running the steps as a cascade. A step that fails is skipped; the others still run.
 */
class LeadEnrichmentService
{
    /** In order: each step can use what the previous ones found (the site and phones lead to the CNPJ, etc.). */
    private const STEPS = [
        GooglePlaceDetailsStep::class,
        WebsiteScrapeStep::class,
        CnpjMatchStep::class,
        CnpjStep::class,
        WebResearchStep::class,
        LineTypeStep::class,
        WhatsAppCheckStep::class,
    ];

    /** After the user picks the company: its registry data and the contacts, no paid steps. */
    private const COMPANY_STEPS = [
        CnpjStep::class,
        WhatsAppCheckStep::class,
    ];

    /** Only the steps that cost nothing (leads:enrich-receita). */
    private const FREE_STEPS = [
        WebsiteScrapeStep::class,
        CnpjMatchStep::class,
        CnpjStep::class,
        WhatsAppCheckStep::class,
    ];

    /** A lead enriched less than this long ago is not paid for again. */
    private const FRESH_DAYS = 30;

    public function __construct(
        private readonly LeadScoringService $scoring,
        private readonly UsageMeter $meter,
    ) {}

    /**
     * $searchId: the search whose batch asked for it, which pays for it (null for "Buscar contatos").
     * $companyOnly: only the registry and the contacts again (the user picked the company).
     * $free: no paid step and no Claude call; the score is recomputed from what the lead has.
     */
    public function enrich(Lead $lead, ?int $searchId = null, bool $companyOnly = false, bool $free = false, bool $manual = false): void
    {
        $this->meter->within(
            ['empresa_id' => $lead->empresa_id, 'prospecting_search_id' => $searchId, 'lead_id' => $lead->id, 'origem' => 'enriquecimento', 'manual' => $manual],
            fn () => $this->run($lead, $companyOnly, $free),
        );
    }

    /**
     * "Escolher empresa": the user's choice among the CNPJ candidates ($cnpj null: none of them).
     * Never replaced by a later match; the company's registry data and contacts are read again.
     */
    public function chooseCompany(Lead $lead, ?string $cnpj): void
    {
        $lead->fill([
            'cnpj' => $cnpj,
            'cnpj_match_status' => $cnpj !== null ? CnpjMatchResult::ENCONTRADO : CnpjMatchResult::NAO_ENCONTRADO,
            'cnpj_match_metodo' => 'manual',
            'cnpj_match_score' => null,
            'cnpj_candidatos' => null,
        ]);

        if ($lead->isDirty('cnpj')) {
            // Data of the company that was there before.
            $lead->fill(['razao_social' => null, 'porte' => null, 'is_mei' => null, 'natureza_juridica' => null, 'decisor_nome' => null, 'decisor_cargo' => null]);
            $lead->socios()->delete();
            $lead->dossie = array_diff_key($lead->dossie ?? [], array_flip(['capital_social', 'filiais', 'outras_empresas', 'homonimos_ignorados', 'contato_receita_ignorado']));
        }

        $lead->save();

        if ($cnpj !== null) {
            $lead->update(['enrichment_status' => 'pending']);
            EnrichLeadJob::dispatch($lead->id, companyOnly: true, manual: true);
        }
    }

    /**
     * Phones learned outside a run (a number the lead's team passed on in a conversation): checked
     * on WhatsApp and scored with the lead's other contacts, which may change the primary. No paid
     * steps and no AI.
     *
     * @param  list<string>  $phones  as written
     */
    public function addPhones(Lead $lead, array $phones, string $origem, ?string $evidencia = null, bool $decisor = false): void
    {
        $ctx = new EnrichmentContext($lead, $lead->empresa?->country ?? 'BR');
        $this->seed($lead, $ctx);

        foreach ($phones as $phone) {
            $ctx->addPhone($phone, $origem, decisor: $decisor, evidencia: $evidencia);
            if ($e164 = Phone::canonical($phone, $ctx->region)) {
                $ctx->referred[] = $e164;
            }
        }

        try {
            app(WhatsAppCheckStep::class)->run($lead, $ctx);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp check of added phones failed', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }

        app(ContactResolverStep::class)->run($lead, $ctx);
        $this->scoring->score($lead);
        $lead->save();
    }

    private function run(Lead $lead, bool $companyOnly = false, bool $free = false): void
    {
        $lead->update(['enrichment_status' => 'running']);

        $ctx = new EnrichmentContext($lead, $lead->empresa?->country ?? 'BR');
        $this->seed($lead, $ctx);

        $steps = match (true) {
            $companyOnly => self::COMPANY_STEPS,
            $free => self::FREE_STEPS,
            default => self::STEPS,
        };

        foreach ($steps as $step) {
            if ($ctx->discarded !== null) {
                break;
            }

            $ctx->beginStep($step);
            try {
                app($step)->run($lead, $ctx);
            } catch (\Throwable $e) {
                $ctx->recordStep('failed', 'provider_error');
                Log::warning('Enrichment step failed', ['lead_id' => $lead->id, 'step' => class_basename($step), 'error' => $e->getMessage()]);
            }
        }

        if ($ctx->discarded !== null) {
            $lead->dossie = array_merge($lead->dossie ?? [], ['descartado' => $ctx->discarded]);
            if (($lead->status ?? 'novo') === 'novo') {
                $lead->status = 'descartado';
            }
        } else {
            app(ContactResolverStep::class)->run($lead, $ctx);
            if ($companyOnly || $free) {
                $this->scoring->score($lead);   // a company choice changes contacts, not fit or pain: no AI call
            } else {
                $this->rescore($lead);
            }
        }

        $stepResults = array_replace($lead->dossie['enrichment']['steps'] ?? [], $ctx->steps);
        $partial = collect($stepResults)->contains(fn ($result) => in_array($result['status'], ['failed', 'unavailable'], true));
        $lead->dossie = array_merge($lead->dossie ?? [], ['enrichment' => [
            'status' => $partial ? 'partial' : 'done',
            'checked_at' => now()->toIso8601String(),
            'steps' => $stepResults,
        ]]);
        $lead->fill(['enrichment_status' => $partial ? 'partial' : 'done', 'enriched_at' => now()])->save();
    }

    /**
     * Reviews, site and registry data make a better judge of fit and pain than the search had, and
     * the contact confidence is now real. Done before "done" so the screen gets the new score with it.
     */
    private function rescore(Lead $lead): void
    {
        try {
            $this->scoring->evaluate($lead->empresa, [$lead]);
        } catch (\Throwable $e) {
            Log::warning('Lead rescoring after enrichment failed', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Queues the best-fit leads of a search, skipping those enriched recently. The search shows
     * "enriching" with a count that moves as each lead finishes, then "done".
     */
    public function queueSearch(ProspectingSearch $search): void
    {
        if (! empty($search->filtros['piloto'])) {
            $this->queueStale($search);
        }

        $leads = Lead::where('empresa_id', $search->empresa_id)
            ->where('prospecting_search_id', $search->id)
            // Found again by a later search: what LGPD purged stays purged, and nothing is paid for them.
            ->whereNotIn('status', ['descartado', 'convertido'])
            ->whereNull('opted_out_at')
            ->where(fn ($q) => $q->whereNull('enriched_at')->orWhere('enriched_at', '<', now()->subDays(self::FRESH_DAYS))
                ->orWhere(fn ($retry) => $retry->whereIn('enrichment_status', ['partial', 'failed'])
                    ->where('enriched_at', '<', now()->subHours(6))))
            ->get()
            ->sortByDesc(fn (Lead $lead) => $lead->fitScore())
            ->take((int) config('services.enrichment.top_n', 30))
            ->values();

        if ($leads->isEmpty()) {
            $search->advance('done');

            return;
        }

        Lead::whereKey($leads->modelKeys())->update(['enrichment_status' => 'pending']);

        // Before dispatching: on a sync queue the batch finishes (and marks the search done) inside dispatch().
        $search->advance('enriching', ['enriquecer' => $leads->count()]);
        $searchId = $search->id;
        $manual = $search->isManual();

        $batch = Bus::batch($leads->map(fn (Lead $lead) => new EnrichLeadJob($lead->id, $searchId, manual: $manual))->all())
            ->name("enrichment:search:{$searchId}")
            ->onQueue('enrichment')
            ->allowFailures()
            // static: the callbacks are serialized with the batch, and must not carry this service along.
            ->progress(static fn () => ProspectingSearch::find($searchId)?->broadcastProgress())
            ->finally(static fn () => ProspectingSearch::find($searchId)?->advance('done'))
            ->dispatch();

        // Saved alone so a "done" written meanwhile by the batch is kept.
        $fresh = $search->fresh();
        $fresh->update(['progress' => array_merge($fresh->progress ?? [], ['batch_id' => $batch->id])]);
    }

    /**
     * The autopilot's stock ages out (prospecting.contact_valid_days) and its searches skip known
     * places: the never approached ones are checked again here, with the free steps only.
     */
    private function queueStale(ProspectingSearch $search): void
    {
        $limit = now()->subDays((int) config('prospecting.contact_valid_days'));

        $ids = Lead::where('empresa_id', $search->empresa_id)
            ->whereIn('source', ['internet', 'manual'])
            ->where('status', 'novo')
            ->whereNull('opted_out_at')
            ->where(fn ($q) => $q->whereNull('prospecting_search_id')->orWhere('prospecting_search_id', '!=', $search->id))
            ->where('enriched_at', '<', $limit)
            ->whereNotIn('enrichment_status', ['pending', 'running'])
            ->whereDoesntHave('outreachAttempts')
            ->whereDoesntHave('contacts', fn ($q) => $q->whereColumn('lead_contacts.valor_e164', 'leads.telefone_e164')
                ->where('verificado_em', '>=', $limit))
            ->orderByDesc('lead_score')
            ->limit((int) config('services.enrichment.top_n', 30))
            ->pluck('id');

        Lead::whereKey($ids)->update(['enrichment_status' => 'pending']);
        foreach ($ids as $id) {
            EnrichLeadJob::dispatch($id, free: true);
        }
    }

    /** Discarded or opted out: nothing more is collected (LGPD purge stays purged). */
    public static function isClosed(Lead $lead): bool
    {
        return $lead->status === 'descartado' || $lead->isOptedOut();
    }

    /** One lead, on demand ("Buscar contatos"). False when nothing may be collected on it. */
    public function queue(Lead $lead): bool
    {
        if (self::isClosed($lead)) {
            return false;
        }

        $lead->update(['enrichment_status' => 'pending']);

        EnrichLeadJob::dispatch($lead->id, manual: true);

        return true;
    }

    /**
     * What the lead already has. The first run takes its phone (from the search or typed by hand);
     * later runs keep the contacts typed by hand, the steps bring back the rest.
     */
    private function seed(Lead $lead, EnrichmentContext $ctx): void
    {
        $contacts = $lead->contacts()->get();

        if ($contacts->isEmpty()) {
            if (trim((string) $lead->telefone) !== '') {
                $origem = $lead->phoneOrigin();
                // Every contact says where it came from (LGPD).
                $evidencia = ['google_places' => 'Google Maps', 'overture' => 'Overture Maps'][$origem] ?? null;
                $ctx->addPhone($lead->telefone, $origem, evidencia: $evidencia);
            }

            return;
        }

        foreach ($contacts->where('origem', 'manual') as $contact) {
            $contact->isPhone()
                ? $ctx->addPhone($contact->valor, 'manual', whatsapp: $contact->tipo === 'whatsapp')
                : $ctx->add($contact->tipo, $contact->valor, 'manual');
        }
    }
}
