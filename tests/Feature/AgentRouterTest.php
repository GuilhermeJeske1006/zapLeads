<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Services\Agents\AgentRouter;
use App\Services\Agents\AgentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Several bots at once: each keeps its conversations and none gets in another's way. */
class AgentRouterTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'bot_ativo' => true]);
    }

    private function bot(string $nome, string $tipo = Agent::TIPO_ATENDIMENTO, bool $publish = true, ?Empresa $empresa = null): Agent
    {
        $service = app(AgentService::class);
        $agent = $service->create($empresa ?? $this->empresa, $nome, ['instrucoes' => "Instruções de {$nome}."], $tipo);
        if ($publish) {
            $service->publish($agent);
        }

        return $agent->refresh();
    }

    private function conversation(?Lead $lead = null, array $extra = []): Conversation
    {
        static $n = 0;
        $n++;

        return Conversation::create($extra + [
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead?->id, 'telefone' => "+55479900000{$n}", 'telefone_e164' => "+55479900000{$n}",
            'status' => 'active', 'last_message_at' => now(),
        ]);
    }

    private function lead(): Lead
    {
        return Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Pizzaria', 'telefone' => '+5547988880000', 'source' => 'internet']);
    }

    public function test_a_conversation_keeps_its_bot_when_another_is_published(): void
    {
        $first = $this->bot('Primeiro');
        $conversation = $this->conversation();
        $router = app(AgentRouter::class);

        $this->assertSame($first->id, $router->agentFor($conversation, Agent::TIPO_ATENDIMENTO)->id);

        $this->bot('Segundo');
        // Even a freshly loaded conversation goes back to the same bot.
        $this->assertSame($first->id, $router->agentFor($conversation->fresh(), Agent::TIPO_ATENDIMENTO)->id);
        $this->assertSame($first->id, $conversation->fresh()->agent_id);
    }

    public function test_two_routing_attempts_return_the_binding_that_was_persisted_first(): void
    {
        $first = $this->bot('Primeiro');
        $this->bot('Segundo');
        $conversation = $this->conversation();
        $stale = $conversation->fresh();
        $router = app(AgentRouter::class);

        $this->assertSame($first->id, $router->agentFor($conversation, Agent::TIPO_ATENDIMENTO)->id);
        $this->assertSame($first->id, $router->agentFor($stale, Agent::TIPO_ATENDIMENTO)->id);
        $this->assertSame($first->id, $stale->agent_id);
        $this->assertSame($first->id, $conversation->fresh()->agent_id);
    }

    public function test_new_conversations_are_spread_over_the_bots_by_load(): void
    {
        $a = $this->bot('A');
        $b = $this->bot('B');
        $router = app(AgentRouter::class);

        $chosen = [];
        foreach (range(1, 4) as $i) {
            $chosen[] = $router->agentFor($this->conversation(), Agent::TIPO_ATENDIMENTO)->id;
        }

        $this->assertSame([$a->id, $b->id, $a->id, $b->id], $chosen);
    }

    public function test_the_owner_continues_with_the_bot_that_talked_to_the_front_desk(): void
    {
        $a = $this->bot('A');
        $b = $this->bot('B');
        $lead = $this->lead();
        $router = app(AgentRouter::class);

        // Loads would send the next conversation to B, but the lead already talks to A.
        $router->agentFor($front = $this->conversation($lead), Agent::TIPO_ATENDIMENTO);
        $this->assertSame($a->id, $front->fresh()->agent_id);
        $router->agentFor($this->conversation(), Agent::TIPO_ATENDIMENTO);

        $this->assertSame($a->id, $router->agentFor($this->conversation($lead), Agent::TIPO_ATENDIMENTO)->id);
    }

    public function test_when_its_bot_cannot_answer_the_conversation_moves_once_and_stays(): void
    {
        $a = $this->bot('A');
        $b = $this->bot('B');
        $router = app(AgentRouter::class);
        $conversation = $this->conversation();
        $router->agentFor($conversation, Agent::TIPO_ATENDIMENTO);
        $this->assertSame($a->id, $conversation->agent_id);

        $a->update(['ativo' => false]);
        $this->assertSame($b->id, $router->agentFor($conversation->fresh(), Agent::TIPO_ATENDIMENTO)->id);

        // A is back, but the conversation is already B's.
        $a->update(['ativo' => true]);
        $this->assertSame($b->id, $router->agentFor($conversation->fresh(), Agent::TIPO_ATENDIMENTO)->id);
    }

    public function test_with_no_bot_available_the_binding_waits_for_it(): void
    {
        $a = $this->bot('A');
        $router = app(AgentRouter::class);
        $conversation = $this->conversation();
        $router->agentFor($conversation, Agent::TIPO_ATENDIMENTO);

        $a->update(['ativo' => false]);
        $this->assertNull($router->agentFor($conversation->fresh(), Agent::TIPO_ATENDIMENTO));
        $this->assertSame($a->id, $conversation->fresh()->agent_id);

        $a->update(['ativo' => true]);
        $this->assertSame($a->id, $router->agentFor($conversation->fresh(), Agent::TIPO_ATENDIMENTO)->id);
    }

    public function test_only_published_bots_of_the_kind_and_of_the_empresa_are_used(): void
    {
        $this->bot('Rascunho', publish: false);
        $this->bot('Prospecção', Agent::TIPO_PROSPECCAO);
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $this->bot('De outra empresa', empresa: $other);
        $router = app(AgentRouter::class);

        $this->assertNull($router->agentFor($this->conversation(), Agent::TIPO_ATENDIMENTO));

        $mine = $this->bot('Meu');
        $this->assertSame($mine->id, $router->agentFor($this->conversation(), Agent::TIPO_ATENDIMENTO)->id);
    }

    public function test_a_conversation_pointing_at_another_tenants_bot_is_not_answered_by_it(): void
    {
        $other = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Outra']);
        $foreign = $this->bot('Alheio', empresa: $other);
        $mine = $this->bot('Meu');
        $conversation = $this->conversation(extra: ['agent_id' => $foreign->id]);

        $this->assertSame($mine->id, app(AgentRouter::class)->agentFor($conversation, Agent::TIPO_ATENDIMENTO)->id);
    }

    public function test_a_lead_busy_in_another_conversation_defers_the_reply_instead_of_dropping_it(): void
    {
        config(['agents.lead_lock_wait_seconds' => 0]);
        Bus::fake([AutoRespondJob::class]);
        $lead = $this->lead();
        $conversation = $this->conversation($lead, ['last_inbound_at' => now()]);
        $this->empresa->update(['bot_ativo' => true]);

        $tenants = app(\App\Services\Tenancy\TenantContext::class);
        $lock = $tenants->runAs($this->empresa, fn () => Cache::lock($tenants->cacheKey("auto_respond:lead:{$lead->id}"), 30));
        $this->assertTrue($lock->get());

        (new AutoRespondJob($conversation, 'Oi'))->handle(
            app(\App\Services\AIService::class), app(\App\Services\WhatsAppService::class), app(\App\Services\Prospecting\OutreachService::class),
            app(\App\Services\Agenda\MeetingService::class), app(\App\Services\Agenda\AvailabilityService::class), $tenants,
        );

        Bus::assertDispatched(AutoRespondJob::class);
        $lock->release();
    }
}
