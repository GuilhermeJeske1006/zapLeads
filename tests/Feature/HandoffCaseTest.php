<?php

namespace Tests\Feature;

use App\Livewire\Handoff\CasesPanel;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\WhatsAppChannel;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Handoff\HandoffService;
use App\Services\Prospecting\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Handovers become cases with a protocol: one per occurrence, the bot out of the subject until closed. */
class HandoffCaseTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;
    private WhatsAppChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday 10:00 in São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        Queue::fake();
        $this->empresa = $this->empresa(['bot_ativo' => true]);
        $this->channel = $this->channel($this->empresa);
    }

    public function test_one_case_per_occurrence_raised_never_lowered(): void
    {
        $conversation = $this->conversation();
        $conversation->messages()->create(['sender' => 'lead', 'message' => 'Me cobraram errado, veja https://x.io/a e o pedido 123456789', 'type' => 'text', 'status' => 'delivered']);
        $handoffs = app(HandoffService::class);

        $first = $handoffs->open($conversation, 'pedido_humano', 'Pediu uma pessoa.');
        $again = $handoffs->open($conversation, 'cobranca');
        $lower = $handoffs->open($conversation, 'outro');

        $this->assertSame($first->id, $again->id);
        $this->assertSame($first->id, $lower->id);
        $case = $first->fresh();
        $this->assertSame([3, 'alta', "conversation:{$conversation->id}:pedido_humano:1"], [$case->tentativas, $case->gravidade, $case->chave_dedupe]);
        $this->assertMatchesRegularExpression('/^VED-[A-HJ-NP-Z2-9]{6}$/', $case->protocolo);
        $this->assertStringNotContainsString('x.io', $case->resumo);
        $this->assertStringNotContainsString('123456789', $case->resumo);
        $this->assertSame($case->id, $conversation->fresh()->handoff_case_id);

        $handoffs->close($case, HandoffCase::RESOLVIDO);
        $next = $handoffs->open($conversation->fresh(), 'pedido_humano');
        $this->assertNotSame($case->id, $next->id);
        $this->assertSame("conversation:{$conversation->id}:pedido_humano:2", $next->chave_dedupe);
    }

    public function test_a_prospect_handover_opens_a_case_and_pauses_the_bot(): void
    {
        $lead = $this->lead($this->empresa);
        $conversation = $this->conversation($lead->id);

        $case = app(OutreachService::class)->askForHuman($conversation, $lead, null, 'duvida_sem_fonte');

        $this->assertSame(['duvida_sem_fonte', 'baixa', $lead->id], [$case->motivo, $case->gravidade, $case->lead_id]);
        $this->assertSame('awaiting_human', $conversation->fresh()->automation_mode);
    }

    public function test_the_contact_line_offers_the_official_number_from_a_commercial_one(): void
    {
        $official = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider' => WhatsAppChannel::PROVIDER_WUZAPI, 'provider_account_id' => 'of',
            'provider_token' => 't', 'nome' => 'Oficial', 'numero' => '+5544991886565', 'ativo' => true, 'funcao' => WhatsAppChannel::FUNCAO_OFICIAL,
        ]);
        $conversation = $this->conversation();
        $case = app(HandoffService::class)->open($conversation, 'operacao_parada');

        $line = app(HandoffService::class)->contactLine($case, $conversation);
        $this->assertStringContainsString($case->protocolo, $line);
        $this->assertStringContainsString('wa.me/5544991886565', $line);

        $onOfficial = $this->conversation(null, $official->id, '+5547911112222');
        $other = app(HandoffService::class)->open($onOfficial, 'cobranca');
        $this->assertStringNotContainsString('wa.me', app(HandoffService::class)->contactLine($other, $onOfficial));
    }

    public function test_the_panel_takes_resolves_and_hands_back_only_its_own_cases(): void
    {
        $this->actingAs($this->empresa->user);
        $handoffs = app(HandoffService::class);
        $taken = $handoffs->open($this->conversation(), 'reclamacao');
        $conversation = $this->conversation(null, null, '+5547911113333');
        $conversation->requestHuman();
        $back = $handoffs->open($conversation, 'pedido_humano');

        $other = $this->empresa();
        $foreign = app(HandoffService::class)->open(Conversation::create([
            'empresa_id' => $other->id, 'telefone' => '+5547911114444', 'status' => 'open', 'whatsapp_channel_id' => $this->channel($other)->id,
        ]), 'outro');

        Livewire::test(CasesPanel::class)
            ->assertSee($taken->protocolo)->assertSee($back->protocolo)->assertDontSee($foreign->protocolo)
            ->call('take', $taken->id)
            ->call('handBack', $back->id)
            ->set('busca', $back->protocolo)->set('filtro', 'todos')
            ->assertSee($back->protocolo)->assertDontSee($taken->protocolo);

        $this->assertSame([HandoffCase::EM_ATENDIMENTO, $this->empresa->user->id], [$taken->fresh()->status, $taken->fresh()->atendente_id]);
        $this->assertSame('human', $taken->conversation->fresh()->automation_mode);
        $this->assertSame(HandoffCase::DEVOLVIDO, $back->fresh()->status);
        $this->assertSame(['bot', null], [$conversation->fresh()->automation_mode, $conversation->fresh()->handoff_case_id]);

        try {
            Livewire::test(CasesPanel::class)->call('resolve', $foreign->id);
            $this->fail('another empresa\'s case must not be found');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        $this->assertTrue($foreign->fresh()->isOpen());
    }

    public function test_returning_to_the_bot_from_the_chat_records_the_hand_back(): void
    {
        $conversation = $this->conversation();
        $case = app(HandoffService::class)->open($conversation, 'pedido_humano');

        $conversation->fresh()->returnToBot();

        $this->assertSame(HandoffCase::DEVOLVIDO, $case->fresh()->status);
        $this->assertNull($conversation->fresh()->handoff_case_id);
    }

    public function test_untaken_cases_are_escalated_once_by_severity_and_never_to_the_contact(): void
    {
        $notifier = Mockery::mock(OwnerWhatsAppNotifier::class);
        $notifier->shouldReceive('notifyHumanNeeded')->once()
            ->withArgs(fn ($empresa, $conversation, $lead, $reason) => str_contains($reason, 'operacao_parada') || str_contains($reason, 'VED-'))
            ->andReturn(true);
        $this->app->instance(OwnerWhatsAppNotifier::class, $notifier);

        $urgent = app(HandoffService::class)->open($this->conversation(), 'operacao_parada');
        app(HandoffService::class)->open($this->conversation(null, null, '+5547911115555'), 'pedido_humano');

        $this->travel(10)->minutes();
        $this->assertSame(0, app(HandoffService::class)->escalateDue());
        $this->travel(10)->minutes();
        $this->assertSame(1, app(HandoffService::class)->escalateDue());
        $this->assertSame(0, app(HandoffService::class)->escalateDue());
        $this->assertNotNull($urgent->fresh()->escalado_em);
    }

    public function test_free_text_reasons_map_to_the_closed_list(): void
    {
        $this->assertSame('operacao_parada', HandoffCase::classify('Socorro, sistema fora do ar!'));
        $this->assertSame('cobranca', HandoffCase::classify('o boleto veio cobrado a mais'));
        $this->assertSame('outro', HandoffCase::classify('quero saber mais'));
    }

    private function conversation(?int $leadId = null, ?int $channelId = null, string $phone = '+5547911110000'): Conversation
    {
        return Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $leadId, 'telefone' => $phone, 'status' => 'open',
            'whatsapp_channel_id' => $channelId ?? $this->channel->id, 'last_inbound_at' => now(),
        ]);
    }
}
