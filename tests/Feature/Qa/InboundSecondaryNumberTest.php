<?php

namespace Tests\Feature\Qa;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Services\Prospecting\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A lead's primary number can change after it was written to; its answer still counts. */
class InboundSecondaryNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_answer_from_a_number_that_is_no_longer_primary_marks_the_lead_replied(): void
    {
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi']);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Cantina', 'telefone' => '+5544999990001', 'source' => 'internet', 'status' => 'abordado']);
        $other = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Lanches', 'telefone' => '+5544999990002', 'source' => 'internet', 'status' => 'abordado']);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'telefone' => '+5544999990003', 'status' => 'active']);

        app(OutreachService::class)->markReplied($empresa->id, $conversation->telefone_e164, $conversation->lead_id);

        $this->assertSame('respondeu', $lead->fresh()->status);
        $this->assertSame('abordado', $other->fresh()->status);
    }
}
