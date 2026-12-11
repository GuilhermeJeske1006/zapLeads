<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\LeadMilestone;
use App\Observers\MeetingMilestoneObserver;
use Illuminate\Console\Command;

class BackfillLeadMilestones extends Command
{
    protected $signature = 'opportunities:backfill {--empresa= : Restrict backfill to one company}';

    protected $description = 'Preserve funnel milestones supported by existing records; never infer interest from a reply';

    public function handle(): int
    {
        Lead::query()->when($this->option('empresa'), fn ($q) => $q->where('empresa_id', $this->option('empresa')))
            ->eachById(function (Lead $lead) {
                $stages = match ($lead->status) {
                    'convertido' => ['abordados', 'responderam', 'convertidos'],
                    'reuniao' => ['abordados', 'responderam', 'reuniao'],
                    'proposta' => ['abordados', 'responderam', 'proposta'],
                    'respondeu' => ['abordados', 'responderam'],
                    'abordado' => ['abordados'],
                    default => [],
                };
                foreach ($stages as $stage) {
                    LeadMilestone::record($lead, $stage, $lead->updated_at);
                }
                $lead->outreachAttempts()->each(function ($attempt) use ($lead) {
                    LeadMilestone::record($lead, 'abordados', $attempt->created_at);
                    if ($attempt->responded_at) {
                        LeadMilestone::record($lead, 'responderam', $attempt->responded_at);
                    }
                });
                $lead->meetings()->each(fn ($meeting) => (new MeetingMilestoneObserver)->saved($meeting));
            });

        return self::SUCCESS;
    }
}
