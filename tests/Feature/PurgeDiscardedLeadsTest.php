<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadContactOutcome;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurgeDiscardedLeadsTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
    }

    public function test_discarding_a_lead_records_when(): void
    {
        $lead = $this->lead('novo');
        $this->assertNull($lead->descartado_em);

        $this->travelTo('2026-10-03 10:00');
        $lead->update(['status' => 'descartado']);
        $this->assertSame('2026-10-03 10:00:00', $lead->fresh()->descartado_em->toDateTimeString());

        $lead->update(['nome' => 'Studio Bella Centro']);
        $this->assertSame('2026-10-03 10:00:00', $lead->fresh()->descartado_em->toDateTimeString(), 'other edits keep the date');

        $lead->update(['status' => 'novo']);
        $this->assertNull($lead->fresh()->descartado_em);
    }

    public function test_purges_personal_data_of_leads_discarded_long_ago(): void
    {
        $this->travelTo(now()->subDays(91));
        $old = $this->lead('descartado');
        $this->travelBack();
        $recent = $this->lead('descartado');
        $active = $this->lead('abordado');

        $this->artisan('leads:purge-discarded')->expectsOutputToContain('1 lead(s)')->assertSuccessful();

        $old->refresh();
        $this->assertSame([0, 0, null, null, null, null], [$old->socios()->count(), $old->contacts()->count(), $old->decisor_nome, $old->cnpj_candidatos, $old->email, $old->dono_confirmado_em]);
        // What the sources were worth stays, without the contact.
        $this->assertSame([[$old->id, null, 'cnpj_receita', 'dono']], LeadContactOutcome::where('lead_id', $old->id)->get()->map(fn ($o) => [$o->lead_id, $o->lead_contact_id, $o->origem, $o->resultado])->all());
        $this->assertSame('+5547999990000', $old->telefone_e164, 'the phone stays: no prospecting it again, opt-out still honored');

        foreach ([$recent, $active] as $kept) {
            $this->assertSame([1, 1, 'Maria de Souza'], [$kept->socios()->count(), $kept->contacts()->count(), $kept->fresh()->decisor_nome]);
        }

        $this->artisan('leads:purge-discarded', ['--days' => 0])->assertFailed();
    }

    private function lead(string $status): Lead
    {
        $lead = Lead::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Studio Bella', 'telefone' => '+55 47 99999-0000', 'status' => $status,
            'decisor_nome' => 'Maria de Souza', 'email' => 'maria@bella.com.br', 'cnpj_candidatos' => [['cnpj' => '11222333000181']],
            'dono_confirmado_em' => now(),
        ]);
        $lead->socios()->create(['empresa_id' => $this->empresa->id, 'nome' => 'MARIA DE SOUZA', 'origem' => 'cnpj_receita']);
        $contact = $lead->contacts()->create(['empresa_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'valor' => '+5547999990000', 'origem' => 'cnpj_receita', 'dono_confirmado_em' => now()]);
        LeadContactOutcome::record($contact, LeadContactOutcome::DONO);

        return $lead;
    }
}
