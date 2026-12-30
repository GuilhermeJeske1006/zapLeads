<?php

namespace Tests\Feature\Audit\Discovery;

use App\Livewire\Leads\LeadDossier;
use App\Livewire\Leads\LeadsTable;
use App\Livewire\Prospecting\ProspectingWizard;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class LeadScreensTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    /** Without the send history the same number would get a second first message. */
    public function test_deleting_leads_keeps_the_history_of_the_approached_and_opted_out(): void
    {
        Queue::fake();
        $empresa = $this->empresa();
        $approached = $this->lead($empresa);
        $this->approached($approached);
        $optedOut = $this->lead($empresa, ['opted_out_at' => now()]);
        $untouched = $this->lead($empresa);

        $table = Livewire::actingAs($empresa->user)->test(LeadsTable::class, ['empresa' => $empresa]);
        $table->call('deleteLead', $approached->id);
        $table->call('deleteAllLeads');

        $this->assertSame([$approached->id, $optedOut->id], Lead::orderBy('id')->pluck('id')->all());
        $this->assertSame('descartado', $approached->fresh()->status);
        $this->assertNull(Lead::find($untouched->id));

        $again = $this->lead($empresa, ['telefone' => $approached->telefone]);
        try {
            app(OutreachService::class)->request($again, manual: true);
            $this->fail('A second first message to the same number was accepted.');
        } catch (OutreachException $e) {
            $this->assertStringContainsString('duplicate_phone', $e->messageKey());
        }
    }

    public function test_delete_all_asks_for_a_typed_confirmation(): void
    {
        $empresa = $this->empresa();

        Livewire::actingAs($empresa->user)->test(LeadsTable::class, ['empresa' => $empresa])
            ->assertSeeHtml('wire:confirm.prompt=');
    }

    /** Opted out, or with a blocked conversation: no screen offers a link to write to the number. */
    public function test_no_whatsapp_link_for_who_asked_to_stop(): void
    {
        $empresa = $this->empresa();
        $search = ProspectingSearch::create([
            'empresa_id' => $empresa->id, 'descricao_empresa' => 'Sistema', 'tipo_cliente' => 'barbearias',
            'radius_km' => 5, 'status' => 'done', 'keywords' => [], 'filtros' => [],
        ]);
        $optedOut = $this->lead($empresa, ['opted_out_at' => now(), 'prospecting_search_id' => $search->id]);
        $blocked = $this->lead($empresa, ['prospecting_search_id' => $search->id]);
        Conversation::create(['empresa_id' => $empresa->id, 'telefone' => $blocked->telefone_e164,
            'telefone_e164' => $blocked->telefone_e164, 'status' => 'blocked']);
        $links = [$this->link($optedOut), $this->link($blocked)];
        $user = $empresa->user;

        $table = Livewire::actingAs($user)->test(LeadsTable::class, ['empresa' => $empresa]);
        $wizard = Livewire::actingAs($user)->withQueryParams(['passo' => 'resultados', 'busca' => $search->id])
            ->test(ProspectingWizard::class, ['empresa' => $empresa]);
        $wizard->assertSee($optedOut->nome);

        foreach ($links as $link) {
            $table->assertDontSee($link);
            $wizard->assertDontSee($link);
        }
        foreach ([$optedOut, $blocked] as $i => $lead) {
            Livewire::actingAs($user)->test(LeadDossier::class, ['empresa' => $empresa])
                ->call('abrir', $lead->id)
                ->assertDontSee($links[$i])
                ->assertSee('Pediu para não receber mensagens');
        }
    }

    private function link(Lead $lead): string
    {
        return 'wa.me/' . ltrim($lead->telefone_e164, '+');
    }
}
