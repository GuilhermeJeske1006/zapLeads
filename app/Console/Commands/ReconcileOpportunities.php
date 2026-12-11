<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\Prospecting\OpportunityFollowUp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ReconcileOpportunities extends Command
{
    protected $signature = 'opportunities:reconcile {--empresa= : Restrict reconciliation to one company}';

    protected $description = 'Reconcile next actions without sending messages';

    public function handle(OpportunityFollowUp $followUp): int
    {
        Empresa::query()->when($this->option('empresa'), fn ($q) => $q->whereKey($this->option('empresa')))
            ->eachById(fn ($empresa) => Cache::lock("opportunities:{$empresa->id}", 240)->get(fn () => $followUp->reconcile($empresa)));

        return self::SUCCESS;
    }
}
