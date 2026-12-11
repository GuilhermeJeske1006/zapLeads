<?php

namespace App\Console\Commands;

use App\Jobs\EnrichLeadJob;
use App\Models\Lead;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Receita\ReceitaImporter;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Crosses the leads with the Receita copy again, with the free enrichment steps only (site, Receita,
 * WhatsApp check): for leads found before the copy was loaded, or after a new month. No Claude call
 * and no paid API.
 *
 * One job per lead on the "enrichment" queue, so no host's command time limit applies. A lead
 * enriched since this copy was loaded is left alone: running it again takes what is still missing.
 */
class EnrichFromReceita extends Command
{
    protected $signature = 'leads:enrich-receita
        {--empresa=* : only these empresas (default: all)}
        {--limit= : at most this many leads; the next run takes the following ones}
        {--todos : also leads that already have a CNPJ}
        {--refazer : also leads already crossed with this copy, or still waiting in the queue}
        {--agora : run here, one by one, instead of queueing}';

    protected $description = 'Cross leads with the Receita copy (CNPJ, partners, phones) without AI or paid APIs';

    public function handle(LeadEnrichmentService $enrichment, ReceitaImporter $importer): int
    {
        $current = $importer->current();
        if ($current === null) {
            $this->error('The Receita copy is empty: run php artisan receita:import first.');

            return self::FAILURE;
        }

        $carregadaEm = Carbon::parse($current->finished_at);

        $pausados = $this->pending($carregadaEm, pausadas: true)->count();
        if ($pausados > 0) {
            $this->warn("{$pausados} lead(s) of paused empresas left out.");
        }

        $ids = $this->pending($carregadaEm)->pluck('id');

        if ($ids->isEmpty()) {
            $this->info('No lead left to cross with this copy (--refazer to run them again).');

            return self::SUCCESS;
        }

        $this->info("Crossing {$ids->count()} lead(s) with the Receita copy {$current->mes} ({$current->ufs})...");

        if (!$this->option('agora')) {
            Lead::whereKey($ids)->update(['enrichment_status' => 'pending']);
            foreach ($ids as $id) {
                EnrichLeadJob::dispatch($id, free: true);
            }
            $this->info('Queued. A worker runs them: php artisan queue:work --queue=default,enrichment');

            return self::SUCCESS;
        }

        $this->withProgressBar($ids, function (int $id) use ($enrichment) {
            if ($lead = Lead::find($id)) {
                $enrichment->enrich($lead, free: true);
            }
        });
        $this->newLine(2);

        $leads = Lead::whereKey($ids);
        $this->table(['Result', 'Leads'], [
            ['CNPJ found', (clone $leads)->whereNotNull('cnpj')->count()],
            ['CNPJ ambiguous (choose in the dossier)', (clone $leads)->where('cnpj_match_status', 'ambiguo')->count()],
            ['CNPJ not found', (clone $leads)->where('cnpj_match_status', 'nao_encontrado')->count()],
            ['Decision maker', (clone $leads)->whereNotNull('decisor_nome')->count()],
            ['Primary WhatsApp', (clone $leads)->where('contact_confidence', '>', 0)->count()],
            ['Discarded (company closed)', (clone $leads)->where('status', 'descartado')->count()],
        ]);

        return self::SUCCESS;
    }

    /** Prospect leads not yet crossed with the copy loaded at $carregadaEm, of the empresas running (or paused). */
    private function pending(Carbon $carregadaEm, bool $pausadas = false): Builder
    {
        return Lead::query()
            ->whereIn('source', ['internet', 'manual'])
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'descartado'))
            ->whereHas('empresa', fn ($q) => $pausadas ? $q->whereNotNull('operacao_pausada_at') : $q->whereNull('operacao_pausada_at'))
            ->when($this->option('empresa'), fn ($q, array $empresas) => $q->whereIn('empresa_id', $empresas))
            ->when(!$this->option('todos'), fn ($q) => $q->whereNull('cnpj'))
            ->when(!$this->option('refazer'), fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('enriched_at')->orWhere('enriched_at', '<', $carregadaEm))
                ->where(fn ($q) => $q->whereNull('enrichment_status')->orWhere('enrichment_status', '!=', 'pending')))
            ->orderBy('id')
            ->when($this->option('limit'), fn ($q, $limit) => $q->limit((int) $limit));
    }
}
