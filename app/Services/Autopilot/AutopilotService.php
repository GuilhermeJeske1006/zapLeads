<?php

namespace App\Services\Autopilot;

use App\Jobs\FindInternetLeadsJob;
use App\Models\ApiUsage;
use App\Models\AutopilotEvent;
use App\Models\AutopilotRun;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\ProspectingSearch;
use App\Services\Places\PlacesDatabase;
use App\Services\Agenda\AvailabilityService;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Runs the prospecting funnel on its own, one round at a time (autopilot:run): queues the day's
 * first messages for the best leads and, when they run short, searches for more. A workflow in
 * code, not an agent with tools: the AI only writes and reads text, and every send still goes
 * through OutreachService (review queue unless the empresa turned auto-send on, daily cap,
 * business hours, opt-out, paused channels). What comes after (enrichment, follow-ups, replies,
 * booking) already runs on its own.
 */
class AutopilotService
{
    private const MAX_RESULTS = 60;

    /** A search still "running" or "enriching" after this is taken for dead. */
    private const STALE_SEARCH_HOURS = 3;

    /** A term and radius that brought nothing new is left alone this long. */
    private const EXHAUSTED_DAYS = 30;

    private const MAX_RADIUS_KM = 50;

    public function __construct(
        private readonly OutreachService $outreach,
        private readonly PlacesDatabase $places,
    ) {}

    /**
     * Why the autopilot can't work for this empresa (keys of "autopilot_blocker_*").
     *
     * @return list<string>
     */
    public function blockers(Empresa $empresa): array
    {
        $user = $empresa->user;
        $channels = $empresa->whatsappChannels()->sendable()->get();

        return array_keys(array_filter([
            // The same rule that lets the user into the app (EnsureOnboardingComplete).
            'plano'       => !$user || (!$user->onboarding_completed_at && !$user->subscribed('default') && !$user->isMasterAdmin()),
            'perfil'      => trim((string) $empresa->descricao_empresa) === '' || self::targets($empresa) === [],
            'endereco'    => !$empresa->latitude && trim($empresa->endereco . $empresa->cidade) === '',
            'canal'       => $channels->isEmpty(),
            'canal_pausado' => $channels->isNotEmpty() && $channels->every->isProspectingPaused(),
            'ia'          => !config('services.anthropic.key'),
            'locais'      => config('places.provider', 'overture') === 'overture' && !$this->places->exists(),
        ]));
    }

    public function run(Empresa $empresa): void
    {
        Cache::lock("autopilot:{$empresa->id}", 120)->get(function () use ($empresa) {
            $empresa->refresh();
            if (!$empresa->piloto_ativo || $empresa->operacao_pausada_at) {
                return;
            }
            $empresa->update(['piloto_ultima_execucao_at' => now()]);

            $run = AutopilotRun::create(['empresa_id' => $empresa->id, 'started_at' => now()]);
            try {
                $result = $this->round($empresa);
                $run->update($result + ['finished_at' => now()]);
                if ($result['status'] !== 'blocked') {
                    $empresa->update(['piloto_ultimo_sucesso_at' => now()]);
                }
            } catch (\Throwable $e) {
                $run->update(['status' => 'failed', 'error_class' => $e::class, 'finished_at' => now()]);
                throw $e;
            }
        });
    }

    private function round(Empresa $empresa): array
    {

            if ($blockers = $this->blockers($empresa)) {
                foreach ($blockers as $blocker) {
                    AutopilotEvent::recordOnce($empresa, 'blocked', ['motivo' => $blocker]);
                }
                return ['status' => 'blocked', 'details' => ['blockers' => $blockers]];
            }

            // Only new searches and first messages stop here: who already replied keeps being answered.
            if ($this->spentToday($empresa) >= $empresa->piloto_gasto_dia_usd) {
                AutopilotEvent::recordOnce($empresa, 'budget', ['teto' => number_format($empresa->piloto_gasto_dia_usd, 2)]);
                return ['status' => 'budget'];
            }

            if ($empresa->agenda_ativa && app(AvailabilityService::class)->freeSlots($empresa) === []) {
                AutopilotEvent::recordOnce($empresa, 'agenda_full');
                return ['status' => 'capacity'];
            }

            $this->approach($empresa);
            $this->replenish($empresa);

            return ['status' => 'completed'];
    }

    /** US$ of paid calls attributed to the empresa since midnight in its timezone. */
    public function spentToday(Empresa $empresa): float
    {
        return (float) ApiUsage::where('empresa_id', $empresa->id)
            ->where('created_at', '>=', $this->startOfToday($empresa))
            ->sum('custo_usd');
    }

    /** First messages queued today, by the autopilot or by hand: both reach strangers from the same number. */
    public function queuedToday(Empresa $empresa): int
    {
        return $empresa->outreachDrafts()
            ->where('etapa', 0)
            ->where('indicacao', false)
            ->where('created_at', '>=', $this->startOfToday($empresa))
            ->count();
    }

    /**
     * Leads worth a first message that never got one, best score first, one per number. A number the
     * empresa already knows (a conversation, a customer of the catalog, another lead that was
     * drafted, approached, moved in the funnel or opted out) is not a stranger.
     *
     * @return Collection<int, Lead>
     */
    public function candidates(Empresa $empresa): Collection
    {
        return $empresa->leads()
            ->whereIn('source', ['internet', 'manual'])
            ->where(fn ($q) => $q->where('status', 'novo')->orWhereNull('status'))
            ->whereNull('opted_out_at')
            ->where(fn ($q) => $q->whereNull('cnpj_match_status')->orWhere('cnpj_match_status', '!=', 'ambiguo'))
            ->whereNotNull('telefone_e164')
            // Still being looked up: the number may change.
            ->where(fn ($q) => $q->whereNull('enrichment_status')->orWhereNotIn('enrichment_status', ['pending', 'running']))
            // Anything ever drafted (skipped ones included) was already decided on.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('outreach_drafts')->whereColumn('outreach_drafts.lead_id', 'leads.id'))
            ->whereDoesntHave('outreachAttempts')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('conversations')
                ->whereColumn('conversations.empresa_id', 'leads.empresa_id')
                ->whereColumn('conversations.telefone_e164', 'leads.telefone_e164'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('leads as outro')
                ->whereColumn('outro.empresa_id', 'leads.empresa_id')
                ->whereColumn('outro.telefone_e164', 'leads.telefone_e164')
                ->whereColumn('outro.id', '!=', 'leads.id')
                ->where(fn ($known) => $known
                    ->whereNotIn('outro.source', ['internet', 'manual'])
                    ->orWhere('outro.status', '!=', 'novo')
                    ->orWhereNotNull('outro.opted_out_at')
                    ->orWhereExists(fn ($d) => $d->selectRaw('1')->from('outreach_drafts')->whereColumn('outreach_drafts.lead_id', 'outro.id'))
                    ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('outreach_attempts')->whereColumn('outreach_attempts.lead_id', 'outro.id'))))
            ->orderByDesc('lead_score')
            ->orderBy('id')
            // Only what isQualified() reads: this runs every round and on the panel.
            ->get(['leads.id', 'telefone_e164', 'enrichment_status', 'contact_confidence', 'ai_insights', 'lead_score'])
            ->filter(fn (Lead $lead) => $lead->isQualified())
            ->unique('telefone_e164')
            ->values();
    }

    private function approach(Empresa $empresa): void
    {
        // Sunday has no send window: drafts would only pile up for Monday.
        if (CarbonImmutable::now($this->timezone($empresa))->isSunday()) {
            return;
        }

        $quota = $empresa->piloto_abordagens_dia - $this->queuedToday($empresa);

        // First messages not sent yet, to review or waiting for their slot: never more than one day
        // of them, so neither an unread queue nor a full channel grows a backlog.
        $waiting = $empresa->outreachDrafts()->where('etapa', 0)->whereIn('status', OutreachDraft::PENDING)->count();
        if ($waiting >= $empresa->piloto_abordagens_dia) {
            if (!$empresa->prospeccao_envio_automatico) {
                AutopilotEvent::recordOnce($empresa, 'review_full', ['total' => $waiting]);
            }
            return;
        }
        $quota = min($quota, $empresa->piloto_abordagens_dia - $waiting);

        if ($quota <= 0) {
            return;
        }

        $queued = 0;
        foreach ($this->candidates($empresa) as $candidate) {
            if ($queued >= $quota) {
                break;
            }
            try {
                $this->outreach->request($empresa->leads()->findOrFail($candidate->id));
                $queued++;
            } catch (OutreachException) {
                // Opted out on a conversation, invalid number: not this one.
            }
        }

        if ($queued > 0) {
            AutopilotEvent::record($empresa, 'queued', ['total' => $queued]);
        }
    }

    /** Searches for more when the stock of leads to approach is below one day of messages. */
    private function replenish(Empresa $empresa): void
    {
        if ($this->candidates($empresa)->count() >= $empresa->piloto_abordagens_dia || $this->isBusySearching($empresa)) {
            return;
        }

        $own = $empresa->prospectingSearches()
            ->where('created_at', '>=', now()->subDays(self::EXHAUSTED_DAYS))
            ->latest('id')
            ->get()
            ->filter(fn (ProspectingSearch $s) => !empty($s->filtros['piloto']));

        $startOfToday = $this->startOfToday($empresa);
        if ($own->filter(fn (ProspectingSearch $s) => $s->created_at->gte($startOfToday))->count() >= $empresa->piloto_buscas_dia) {
            return;
        }

        $target = $this->nextTarget($empresa, $own);
        if ($target === null) {
            AutopilotEvent::recordOnce($empresa, 'exhausted', [], 24);
            return;
        }

        [$tipo, $radius] = $target;
        $search = ProspectingSearch::create([
            'empresa_id'        => $empresa->id,
            'descricao_empresa' => $empresa->descricao_empresa,
            'tipo_cliente'      => $tipo,
            'latitude'          => $empresa->latitude,
            'longitude'         => $empresa->longitude,
            'radius_km'         => $radius,
            'filtros'           => ['so_whatsapp' => true, 'piloto' => true, 'apenas_novos' => true],
            'keywords'          => [],
            'status'            => 'queued',
        ]);

        FindInternetLeadsJob::dispatch($search->id, self::MAX_RESULTS);

        AutopilotEvent::record($empresa, 'search', ['tipo' => $tipo, 'raio' => $radius]);
    }

    private function isBusySearching(Empresa $empresa): bool
    {
        return $empresa->prospectingSearches()
            ->where('updated_at', '>=', now()->subHours(self::STALE_SEARCH_HOURS))
            ->get()
            ->contains(fn (ProspectingSearch $s) => $s->isActive());
    }

    /**
     * The customer type and radius to search next: the closest radius first, each type in turn;
     * pairs that came back empty are skipped.
     *
     * @param  Collection<int, ProspectingSearch>  $own  the autopilot's searches of the last days, newest first
     * @return array{string, float}|null
     */
    private function nextTarget(Empresa $empresa, Collection $own): ?array
    {
        $base = (float) ($empresa->raio_atendimento ?: 5);
        $radii = array_values(array_unique(array_map(fn (float $r) => (float) min(self::MAX_RADIUS_KM, $r), [$base, $base * 2, $base * 4])));

        foreach ($radii as $radius) {
            $open = [];
            foreach (self::targets($empresa) as $tipo) {
                $last = $own->first(fn (ProspectingSearch $s) => $s->tipo_cliente === $tipo && (float) $s->radius_km === $radius);
                // Done with nothing new: this pair is used up. A failed search can be tried again.
                if ($last && $last->status === 'done' && (int) $last->results_count === 0) {
                    continue;
                }
                $open[$tipo] = $last?->id ?? 0;
            }

            if ($open !== []) {
                asort($open);

                return [(string) array_key_first($open), $radius];
            }
        }

        return null;
    }

    /** @return list<string> the ideal customer's types, from Minha Empresa */
    private static function targets(Empresa $empresa): array
    {
        $tipos = array_map(fn (string $t) => mb_substr(trim($t), 0, 80), preg_split('/[,;\n]+/', (string) $empresa->tipo_cliente_alvo) ?: []);

        return array_values(array_unique(array_filter($tipos, fn (string $t) => $t !== '')));
    }

    private function startOfToday(Empresa $empresa): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone($empresa))->startOfDay()->setTimezone(config('app.timezone'));
    }

    private function timezone(Empresa $empresa): string
    {
        return $empresa->timezone ?: config('app.timezone');
    }
}
