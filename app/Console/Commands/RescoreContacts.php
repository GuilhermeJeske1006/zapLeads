<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Services\Enrichment\Steps\ContactResolverStep;
use Illuminate\Console\Command;

/**
 * Scores every lead's phones again from what lead_contacts holds (no new search, no calls) and
 * picks the primary contact and the strategy. For after a change in config/enrichment.php.
 */
class RescoreContacts extends Command
{
    protected $signature = 'leads:rescore-contacts';

    protected $description = 'Score lead contacts again (config/enrichment.php) and pick the primary WhatsApp and strategy';

    public function handle(ContactResolverStep $resolver): int
    {
        $count = 0;
        Lead::whereHas('contacts')->chunkById(200, function ($leads) use ($resolver, &$count) {
            foreach ($leads as $lead) {
                $resolver->rescore($lead);
                $lead->save();
                $count++;
            }
        });

        $this->info("Contacts of {$count} lead(s) scored again.");

        return self::SUCCESS;
    }
}
