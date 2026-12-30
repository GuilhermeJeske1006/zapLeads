<?php

namespace Tests\Feature\Audit\Discovery;

use App\Jobs\EnrichLeadJob;
use App\Livewire\Leads\LeadDossier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class DossierActionsTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    /** queueSearch skips discarded/opted-out leads (LGPD purge stays purged); the button must too. */
    public function test_find_contacts_is_refused_for_an_opted_out_lead(): void
    {
        Queue::fake();
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, ['status' => 'descartado', 'opted_out_at' => now()]);

        Livewire::actingAs($empresa->user)->test(LeadDossier::class, ['empresa' => $empresa])
            ->call('abrir', $lead->id)
            ->call('buscarContatos');

        Queue::assertNotPushed(EnrichLeadJob::class);
    }
}
