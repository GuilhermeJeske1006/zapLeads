<?php

namespace Tests\Feature\Audit\Inbound;

use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\Lead;
use App\Services\Agents\ProspectingAgentAdapter;
use App\Services\InboundMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** The owner's number passed by the front desk must become a contact of the lead, whatever the bot does next. */
class ReferralNotLostTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const OWNER = '+5547996918841';
    private const TEXT = 'Bom dia! o número do dono é 47 99691-8841';

    public function test_control_without_time_words_is_recorded(): void
    {
        [$lead, $conversation, $channel] = $this->scene(['automation_mode' => 'human']);

        $this->receive($channel, $lead, 'o número do dono é 47 99691-8841');

        $this->assertOwnerContact($lead);
    }

    public function test_recorded_when_a_person_is_handling_the_conversation(): void
    {
        [$lead, , $channel] = $this->scene(['automation_mode' => 'human']);

        $this->receive($channel, $lead, self::TEXT);

        $this->assertOwnerContact($lead);
    }

    public function test_recorded_when_the_ai_reply_fails(): void
    {
        [$lead, , $channel] = $this->scene();

        $this->receive($channel, $lead, self::TEXT);

        $this->assertOwnerContact($lead);
    }

    public function test_recorded_when_the_number_comes_first_in_a_burst(): void
    {
        [$lead, , $channel] = $this->scene();
        $this->mock(ProspectingAgentAdapter::class, fn (MockInterface $m) => $m
            ->shouldReceive('conduct')->andReturn(['mensagem' => 'Obrigada!', 'etapa' => null, 'reuniao_quando' => null]));
        Queue::fake([AutoRespondJob::class]);

        $this->receive($channel, $lead, self::TEXT);
        $this->receive($channel, $lead, 'é o João');
        foreach (Queue::pushed(AutoRespondJob::class) as $job) {
            app()->call([$job, 'handle']);
        }

        $this->assertOwnerContact($lead);
    }

    public function test_recorded_outside_the_bot_hours(): void
    {
        [$lead, , $channel] = $this->scene();
        $lead->empresa->update(['bot_horario_inicio' => '09:00', 'bot_horario_fim' => '10:00', 'piloto_ativo' => false]);
        $this->travelTo(now($lead->empresa->timezone ?: 'America/Sao_Paulo')->setTime(23, 0));

        $this->receive($channel, $lead, self::TEXT);

        $this->assertOwnerContact($lead);
    }

    private function scene(array $conversation = []): array
    {
        $this->fakeWuzapi();
        $empresa = $this->empresa(['bot_ativo' => true]);
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa);
        $this->approached($lead);
        $chat = Conversation::create($conversation + [
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'telefone' => $lead->telefone_e164,
            'telefone_e164' => $lead->telefone_e164, 'status' => 'active', 'whatsapp_channel_id' => $channel->id,
        ]);

        return [$lead, $chat, $channel];
    }

    private function receive($channel, Lead $lead, string $text): void
    {
        app(InboundMessageService::class)->store($channel, $lead->telefone_e164, $text, null, 'Atendimento');
    }

    private function assertOwnerContact(Lead $lead): void
    {
        $this->assertTrue($lead->contacts()->where('valor_e164', self::OWNER)->exists(), "Owner's number was lost.");
    }
}
