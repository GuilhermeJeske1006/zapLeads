<?php

namespace Tests\Feature\Audit\Inbound;

use App\Models\OutreachDraft;
use App\Services\WhatsApp\PhoneSentMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class PhoneSentColdDraftTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    public function test_a_lead_a_person_already_wrote_to_gets_no_cold_introduction(): void
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa);
        $draft = OutreachDraft::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => 'approved',
            'whatsapp_channel_id' => $channel->id, 'scheduled_for' => now()->addHour(),
            'texto_final' => 'Oi, aqui é a Ana. Vocês ainda marcam horário pelo WhatsApp?',
        ]);

        app(PhoneSentMessage::class)->record($channel, $lead->telefone_e164, 'Oi João, sou o Guilherme, passei aí ontem', 'PHONE1');

        $this->assertSame('skipped', $draft->fresh()->status, 'Cold introduction still queued after a person wrote from the phone.');
    }
}
