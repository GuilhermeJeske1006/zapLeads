<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\CustomerMilestone;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\User;
use App\Models\VeddiCliente;
use App\Services\Handoff\HandoffService;
use App\Services\Metrics\FunnelReport;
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

    public function test_outcomes_separate_held_no_show_and_unknown_meetings_and_count_post_sale_and_handoffs(): void
    {
        $user = User::factory()->create();
        $empresa = Empresa::create(['user_id' => $user->id, 'nome' => 'Veddi']);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Cantina', 'telefone' => '+5547999990000']);
        foreach ([Meeting::RESULT_HELD, Meeting::RESULT_HELD, Meeting::RESULT_NO_SHOW, Meeting::RESULT_UNKNOWN] as $i => $result) {
            Meeting::create([
                'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => Meeting::SCHEDULED,
                'starts_at' => now()->subDays(2)->addHours($i), 'ends_at' => now()->subDays(2)->addHours($i)->addMinutes(30),
                'slot_key' => 'slot-' . $i, 'resultado' => $result,
            ]);
        }
        $cliente = VeddiCliente::create(['empresa_id' => $empresa->id, 'external_company_id' => 'cmp_1', 'etapa' => 'ativo']);
        CustomerMilestone::create(['empresa_id' => $empresa->id, 'veddi_cliente_id' => $cliente->id, 'marco' => CustomerMilestone::TRIAL, 'occurred_at' => now()->subDay()]);
        CustomerMilestone::create(['empresa_id' => $empresa->id, 'veddi_cliente_id' => $cliente->id, 'marco' => CustomerMilestone::ACTIVATED, 'occurred_at' => now()]);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999990000', 'status' => 'active']);
        app(HandoffService::class)->open($conversation, 'reclamacao', 'Atraso');

        $outcomes = app(FunnelReport::class)->outcomes($empresa->id, now()->subDays(30));

        $this->assertSame(2, $outcomes['meetings_held']);
        $this->assertSame(1, $outcomes['no_show']);
        $this->assertSame(1, $outcomes['meetings_unknown']);
        $this->assertSame(1, $outcomes['trials']);
        $this->assertSame(1, $outcomes['activated']);
        $this->assertStringContainsString(' 1', (string) $outcomes['handoffs']);
        $this->assertSame(0, $outcomes['opt_ins']);
    }
}
