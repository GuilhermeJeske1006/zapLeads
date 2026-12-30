<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Notifications\ProspectNeedsYou;
use App\Services\AIService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class BotReplyGuardsTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 10:00 in São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        Queue::fake();
        $this->fakeWuzapi();
        $this->empresa = $this->empresa(['bot_ativo' => true]);
    }

    public function test_a_burst_gets_one_answer_and_a_chatty_conversation_is_handed_over(): void
    {
        $conversation = $this->conversation($this->prospect());
        $first = $this->inbound($conversation, 'oi');
        $this->inbound($conversation, 'tudo bem?');
        $ai = Mockery::mock(AIService::class);
        $ai->shouldNotReceive('conduzirProspeccao');
        $this->app->instance(AIService::class, $ai);

        app()->call([new AutoRespondJob($conversation, 'oi', $first->id), 'handle']);

        for ($i = 0; $i < AutoRespondJob::DAILY_LIMIT; $i++) {
            $conversation->messages()->create(['sender' => 'user', 'message' => 'x', 'type' => 'text', 'status' => 'sent', 'ai_generated' => true]);
        }
        $last = $this->inbound($conversation, 'e aí');
        app()->call([new AutoRespondJob($conversation, 'e aí', $last->id), 'handle']);

        Notification::assertSentTo($this->empresa->user, ProspectNeedsYou::class, fn ($n) => $n->motivo === ProspectNeedsYou::HUMAN);
    }

    public function test_the_message_that_hands_over_is_sent_and_then_the_bot_goes_quiet(): void
    {
        $conversation = $this->conversation($this->prospect());
        $this->aiReplies('Sou o atendimento automático. Alguém da empresa assume.', null, etapa: 'humano');

        $this->respond($conversation, 'vc é um robô?');
        $this->respond($conversation, 'alô?'); // the mock allows one AI call only

        $this->assertSame(['Sou o atendimento automático. Alguém da empresa assume.'], $conversation->messages()->where('sender', 'user')->pluck('message')->all());
        $this->assertSame('awaiting_human', $conversation->fresh()->automation_mode);
    }

    public function test_nothing_is_sent_when_a_person_takes_over_while_the_ai_is_writing(): void
    {
        $conversation = $this->conversation($this->prospect());
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('conduzirProspeccao')->once()->andReturnUsing(function () use ($conversation) {
            $conversation->fresh()->takeOver();

            return ['mensagem' => 'Alguém da empresa te responde.', 'etapa' => 'humano', 'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false];
        });
        $this->app->instance(AIService::class, $ai);

        $this->respond($conversation, 'quero falar com uma pessoa');

        $this->assertSame(0, $conversation->messages()->where('sender', 'user')->count());
        $this->assertSame('human', $conversation->fresh()->automation_mode);
    }

    private function prospect(array $attributes = []): Lead
    {
        $lead = $this->lead($this->empresa, $attributes);
        $this->approached($lead);

        return $lead->fresh();
    }

    private function conversation(Lead $lead): Conversation
    {
        return Conversation::create([
            'empresa_id'          => $lead->empresa_id,
            'lead_id'             => $lead->id,
            'telefone'            => $lead->telefone_e164,
            'status'              => 'active',
            'whatsapp_channel_id' => $this->empresa->defaultChannel()?->id ?? $this->channel($this->empresa)->id,
            'last_inbound_at'     => now(),
        ]);
    }

    private function inbound(Conversation $conversation, string $text): Message
    {
        return $conversation->messages()->create(['sender' => 'lead', 'message' => $text, 'type' => 'text', 'status' => 'delivered']);
    }

    private function respond(Conversation $conversation, string $text): void
    {
        $message = $this->inbound($conversation, $text);

        app()->call([new AutoRespondJob($conversation->fresh(), $text, $message->id), 'handle']);
    }

    private function aiReplies(string $mensagem, ?string $inicio, bool $cancelled = false, ?string $etapa = null): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'mensagem'          => $mensagem,
            'etapa'             => $etapa ?? ($inicio ? 'agendada' : 'diagnostico'),
            'reuniao_quando'    => $inicio || $etapa === 'agendada' ? 'quinta às 15h' : null,
            'reuniao_inicio'    => $inicio,
            'reuniao_cancelada' => $cancelled,
        ]);
        $this->app->instance(AIService::class, $ai);
    }
}
