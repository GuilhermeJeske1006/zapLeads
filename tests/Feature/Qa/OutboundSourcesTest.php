<?php

namespace Tests\Feature\Qa;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Services\Prospecting\LeadMemory;
use App\Services\Prospecting\OutreachWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What the writing of a message may see: no owner's CPF, and send times are not quotable numbers. */
class OutboundSourcesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_cpf_saved_in_a_lead_name_never_reaches_the_writer(): void
    {
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi']);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'MARIA SILVA 02111904970', 'telefone' => '+5544999990001', 'source' => 'internet']);

        $this->assertSame('MARIA SILVA', OutreachWriter::leadData($lead)['nome']);
    }

    public function test_send_times_are_taken_out_of_the_quotable_history(): void
    {
        $this->assertSame(
            "- primeira mensagem enviada em \n[conversa, última mensagem em ]\ncontato: chama dia 05/01",
            LeadMemory::withoutSendTimes("- primeira mensagem enviada em 2026-12-30 10:59\n[conversa, última mensagem em 2026-12-30 11:59]\ncontato: chama dia 05/01"),
        );
    }
}
