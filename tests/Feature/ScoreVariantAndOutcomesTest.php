<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Services\Scoring\LeadScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScoreVariantAndOutcomesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_score_variant_changes_the_weights_and_is_recorded(): void
    {
        $lead = new Lead(['ai_insights' => ['match_score' => 80, 'dor_score' => 90], 'contact_confidence' => 50]);

        app(LeadScoringService::class)->score($lead);
        $this->assertSame('v2', $lead->ai_insights['score_variant']);
        $baseline = $lead->lead_score;

        config(['scoring.variant' => 'necessidade']);
        app(LeadScoringService::class)->score($lead);
        $this->assertSame('necessidade', $lead->ai_insights['score_variant']);
        $this->assertSame($baseline + 9, $lead->lead_score);

        // A broken variant falls back to the baseline instead of a skewed score.
        config(['scoring.variant' => 'quebrada', 'scoring.variants.quebrada' => ['fit' => 1.0, 'dor' => 1.0]]);
        $this->assertSame(LeadScoringService::WEIGHTS, LeadScoringService::weights());
    }
}
