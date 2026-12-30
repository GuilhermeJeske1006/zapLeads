<?php

namespace App\Console\Commands;

use App\Models\Lead;
use Illuminate\Console\Command;

/**
 * LGPD: personal data of leads discarded long ago goes away (partners, contacts, the decision
 * maker's name, the CNPJ candidates). The lead itself and its phone stay, so it isn't prospected
 * again and an opt-out is still honored.
 */
class PurgeDiscardedLeads extends Command
{
    protected $signature = 'leads:purge-discarded {--days= : discarded at least this long ago (default: LEAD_DISCARDED_RETENTION_DAYS, 90)}';

    protected $description = 'Delete partners and contacts of leads discarded more than N days ago';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('services.enrichment.discarded_retention_days', 90));
        if ($days < 1) {
            $this->error('--days must be at least 1.');
            return self::FAILURE;
        }

        $purged = 0;
        Lead::where('status', 'descartado')
            ->where('descartado_em', '<', now()->subDays($days))
            ->where(fn ($q) => $q->has('socios')->orHas('contacts')->orWhereNotNull('decisor_nome')->orWhereNotNull('cnpj_candidatos')->orWhereNotNull('memoria')
                ->orWhereNotNull('dossie->outras_empresas')->orWhereNotNull('dossie->pesquisa_web')->orWhereNotNull('dossie->decisor_fonte'))
            ->chunkById(200, function ($leads) use (&$purged) {
                foreach ($leads as $lead) {
                    $lead->socios()->delete();
                    $lead->contacts()->delete();
                    $lead->forceFill([
                        'decisor_nome' => null, 'decisor_cargo' => null, 'cnpj_candidatos' => null, 'email' => null, 'instagram' => null,
                        'dono_confirmado_em' => null,
                        // What the contacts said about themselves and their business.
                        'memoria' => null, 'memoria_atualizada_em' => null,
                        // The owners' names are in their other companies and in what the web research found.
                        'dossie' => array_diff_key($lead->dossie ?? [], ['outras_empresas' => true, 'pesquisa_web' => true, 'decisor_fonte' => true]) ?: null,
                    ])->save();
                    $purged++;
                }
            });

        $this->info("Personal data removed from {$purged} lead(s) discarded more than {$days} days ago.");

        return self::SUCCESS;
    }
}
