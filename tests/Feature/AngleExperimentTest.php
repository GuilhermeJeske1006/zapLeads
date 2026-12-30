<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachAttempt;
use App\Models\User;
use App\Services\AIService;
use App\Services\Prospecting\AngleExperiment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Lottery;
use Tests\TestCase;

class AngleExperimentTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $this->lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '+55 47 99999-8888']);
    }

    protected function tearDown(): void
    {
        Lottery::determineResultsNormally();

        parent::tearDown();
    }

    public function test_suggests_the_angle_sent_least_until_every_angle_has_enough_sends(): void
    {
        $experiment = app(AngleExperiment::class);

        $this->assertSame('observacao', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true));
        $this->assertSame('dor_do_segmento', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: false));

        $this->attempts('observacao', 1);
        $this->attempts('dor_do_segmento', 1);
        $this->assertSame('roteamento', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true));

        // A clear leader is not suggested before the others reach the minimum.
        $this->attempts('observacao', AngleExperiment::MIN_SENDS, replies: 70);
        $this->attempts('dor_do_segmento', AngleExperiment::MIN_SENDS, replies: 2);
        $this->attempts('roteamento', AngleExperiment::MIN_SENDS - 1);
        $this->assertNull($experiment->winner($experiment->stats($this->empresa->id)));
        $this->assertSame('roteamento', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true));
    }

    public function test_after_the_minimum_the_best_reply_rate_wins_and_the_rest_still_get_explored(): void
    {
        $this->attempts('observacao', AngleExperiment::MIN_SENDS, replies: 3);
        $this->attempts('dor_do_segmento', AngleExperiment::MIN_SENDS + 10, replies: 30);
        $this->attempts('roteamento', AngleExperiment::MIN_SENDS, replies: 20);
        // Replies to a follow-up don't count for the first message's angle.
        $this->attempts('roteamento', 30, replies: 30, etapa: 1);
        $experiment = app(AngleExperiment::class);

        $this->assertSame('dor_do_segmento', $experiment->winner($experiment->stats($this->empresa->id)));
        $this->assertSame(['envios' => AngleExperiment::MIN_SENDS, 'respostas' => 20, 'taxa' => 0.2], $experiment->stats($this->empresa->id)['roteamento']);

        Lottery::alwaysLose();
        $this->assertSame('dor_do_segmento', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true));

        // Exploration: the other angle sent least.
        Lottery::alwaysWin();
        $this->assertSame('observacao', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true));
        // Without a hook "observacao" is out: the only other angle goes.
        $this->assertSame('roteamento', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: false));
    }

    public function test_only_the_angles_that_passed_review_compete(): void
    {
        $this->attempts('observacao', AngleExperiment::MIN_SENDS, replies: 20);
        $this->attempts('dor_do_segmento', AngleExperiment::MIN_SENDS, replies: 5);
        $this->attempts('roteamento', AngleExperiment::MIN_SENDS, replies: 1);
        Lottery::alwaysLose();

        $this->assertSame('dor_do_segmento', app(AngleExperiment::class)->suggest($this->empresa->id, ['dor_do_segmento', 'roteamento'], hasHook: true));
        $this->assertSame('roteamento', app(AngleExperiment::class)->suggest($this->empresa->id, ['roteamento'], hasHook: false));
    }

    public function test_each_empresa_runs_its_own_test(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $lead = Lead::create(['empresa_id' => $other->id, 'nome' => 'X', 'telefone' => '+55 47 99999-0000']);
        foreach (range(1, 5) as $i) {
            OutreachAttempt::create(['empresa_id' => $other->id, 'lead_id' => $lead->id, 'canal' => 'api', 'mensagem' => 'Oi?', 'variante' => 'observacao', 'etapa' => 0]);
        }

        $this->assertSame(0, app(AngleExperiment::class)->stats($this->empresa->id)['observacao']['envios']);
        $this->assertSame('observacao', app(AngleExperiment::class)->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true));
    }

    public function test_performance_hint_stays_null_without_signal_and_summarizes_mature_conversions(): void
    {
        $experiment = app(AngleExperiment::class);
        $this->assertNull($experiment->performanceHint($this->empresa->id));

        $this->attempts('observacao', 4, replies: 2);
        $this->assertNull($experiment->performanceHint($this->empresa->id));

        $this->attempts('observacao', 1, replies: 0);
        $this->attempts('dor_do_segmento', 5, replies: 1);

        $hint = $experiment->performanceHint($this->empresa->id);
        $this->assertNotNull($hint);
        $this->assertNull($hint['vencedor']);
        $this->assertSame(['envios' => 5, 'conversoes' => 2, 'taxa_pct' => 40.0], $hint['angulos']['observacao']);
        $this->assertSame(['envios' => 5, 'conversoes' => 1, 'taxa_pct' => 20.0], $hint['angulos']['dor_do_segmento']);
    }

    public function test_a_segment_with_its_own_winner_follows_it_and_the_others_follow_the_empresa(): void
    {
        $min = AngleExperiment::MIN_SENDS;
        $this->attempts('observacao', $min, replies: 25);
        $this->attempts('dor_do_segmento', $min);
        $this->attempts('roteamento', $min);
        $this->attempts('dor_do_segmento', $min, replies: 20, segment: 'Barbearia');
        $this->attempts('observacao', $min, replies: 1, segment: 'Barbearia');
        $this->attempts('roteamento', $min, replies: 1, segment: 'Barbearia');
        $experiment = app(AngleExperiment::class);
        Lottery::alwaysLose();

        $this->assertSame('dor_do_segmento', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true, segment: 'Barbearia'));
        $this->assertSame('observacao', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true, segment: 'Restaurante'));
        $this->assertSame('observacao', $experiment->suggest($this->empresa->id, AIService::ANGULOS, hasHook: true));
    }

    private function attempts(string $angle, int $count, int $replies = 0, int $etapa = 0, ?string $segment = null): void
    {
        foreach (range(1, $count) as $i) {
            $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Contato fictício', 'telefone' => '+5547999998888']);
            if ($i <= $replies) {
                \App\Models\LeadMilestone::record($lead, 'interesse', evidence: 'Interesse explícito fictício.');
            }
            $attempt = OutreachAttempt::create([
                'empresa_id'   => $this->empresa->id,
                'lead_id'      => $lead->id,
                'canal'        => 'assisted',
                'mensagem'     => 'Oi?',
                'variante'     => $angle,
                'etapa'        => $etapa,
                'segmento'     => $segment,
                'responded_at' => $i <= $replies ? now() : null,
            ]);
            $attempt->forceFill(['created_at' => now()->subDays(8)])->save();
        }
    }
}
