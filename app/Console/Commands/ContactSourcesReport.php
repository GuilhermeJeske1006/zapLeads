<?php

namespace App\Console\Commands;

use App\Models\LeadContactOutcome;
use App\Services\Enrichment\ContactScorer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * How often each contact source led to the owner, from what conversations showed
 * (lead_contact_outcomes): the owner confirmed by name ("dono") or the number passed the owner's
 * contact on ("empresa"). Compare the rate with the source's weight in config/enrichment.php.
 */
class ContactSourcesReport extends Command
{
    protected $signature = 'leads:contact-sources
        {--empresa= : only this empresa id}
        {--days= : only outcomes of the last N days}';

    protected $description = 'Show how often each contact source led to the owner (to tune config/enrichment.php)';

    public function handle(): int
    {
        $rows = LeadContactOutcome::query()
            ->when($this->option('empresa'), fn ($q, $id) => $q->where('empresa_id', (int) $id))
            ->when($this->option('days'), fn ($q, $days) => $q->where('created_at', '>=', now()->subDays((int) $days)))
            ->groupBy('origem')
            ->get([
                'origem',
                DB::raw("sum(case when resultado = 'dono' then 1 else 0 end) as dono"),
                DB::raw("sum(case when resultado = 'empresa' then 1 else 0 end) as empresa"),
                // Not "confianca": the model's integer cast would truncate the average.
                DB::raw('avg(confianca) as media_confianca'),
            ]);

        if ($rows->isEmpty()) {
            $this->info('No outcomes yet: they come from replies (owner confirmed by name, or a referral).');
            return self::SUCCESS;
        }

        $this->table(
            ['Source', 'Weight', 'Owner', 'Company', 'Owner rate', 'Avg score'],
            $rows->sortByDesc(fn ($row) => [(int) $row->dono + (int) $row->empresa, $row->origem])->map(fn ($row) => [
                $row->origem,
                ContactScorer::base($row->origem),
                (int) $row->dono,
                (int) $row->empresa,
                round(100 * (int) $row->dono / ((int) $row->dono + (int) $row->empresa)) . '%',
                $row->media_confianca !== null ? (int) round((float) $row->media_confianca) : '-',
            ])->values()->all(),
        );
        $this->line('Weight: base score of the source (config/enrichment.php). Few outcomes say little: wait for a few dozen per source.');

        return self::SUCCESS;
    }
}
