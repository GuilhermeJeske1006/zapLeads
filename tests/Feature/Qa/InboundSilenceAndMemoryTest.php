<?php

namespace Tests\Feature\Qa;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Services\AIService;
use App\Services\Prospecting\LeadMemory;
use App\Services\Prospecting\SilenceFollowUp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class InboundSilenceAndMemoryTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake();
        Notification::fake();
        $this->empresa = $this->empresa(['bot_ativo' => true, 'timezone' => 'America/Sao_Paulo']);
    }

    /** A conversation opened by the contact's own message has no lead_id: the number says who it is. */
    public function test_a_prospect_known_only_by_the_number_is_left_alone(): void
    {
        config(['prospecting.silence_commercial' => false]);
        $lead = $this->lead($this->empresa);
        $conversation = $this->conversation($lead->telefone_e164);

        $this->ask($conversation);
        $this->travel(20)->minutes();
        app(SilenceFollowUp::class)->sweep();

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
        Notification::assertNothingSent();
        $this->assertNull($conversation->fresh()->silencio_message_id);
    }

    public function test_what_arrives_while_the_summary_is_written_is_summarized_next_time(): void
    {
        config(['prospecting.memoria_ia' => true]);
        $lead = $this->lead($this->empresa);
        $conversation = $this->conversation($lead->telefone_e164, $lead->id);
        $conversation->messages()->create(['sender' => 'lead', 'message' => 'anotamos no papel', 'type' => 'text', 'status' => 'delivered']);
        $this->travel(2)->minutes();

        $transcripts = new \ArrayObject();
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldReceive('resumirLead')->twice()
            ->andReturnUsing(function (array $previous, string $transcript) use ($transcripts, $conversation) {
                $transcripts[] = $transcript;
                if (count($transcripts) === 1) {
                    $conversation->messages()->create(['sender' => 'lead', 'message' => 'o dono chega as 18h', 'type' => 'text', 'status' => 'delivered']);
                    $this->travel(5)->seconds();
                }

                return ['resumo' => 'ok'];
            }));

        app(LeadMemory::class)->remember($lead->fresh());
        $this->travel(2)->minutes();
        app(LeadMemory::class)->remember($lead->fresh());

        $this->assertStringContainsString('o dono chega as 18h', $transcripts[1] ?? '');
    }

    public function test_memory_keeps_dates_and_drops_phones(): void
    {
        $memory = LeadMemory::clean(['combinados' => ['retornar em 05/01 14h', 'demo dia 12/01/2027'], 'resumo' => 'dono no 44 99912-3456 ou 3333-4444']);

        $this->assertSame(['retornar em 05/01 14h', 'demo dia 12/01/2027'], $memory['combinados']);
        $this->assertStringNotContainsString('99912', $memory['resumo']);
        $this->assertStringNotContainsString('3333', $memory['resumo']);
    }

    private function conversation(string $phone, ?int $leadId = null): Conversation
    {
        return Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $leadId, 'telefone' => $phone, 'status' => 'active',
            'whatsapp_channel_id' => $this->channel($this->empresa)->id, 'last_inbound_at' => now(),
        ]);
    }

    private function ask(Conversation $conversation): void
    {
        $reply = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Faz sentido para vocês?', 'type' => 'text', 'status' => 'sent', 'ai_generated' => true]);
        app(SilenceFollowUp::class)->watch($conversation, $reply);
    }
}
