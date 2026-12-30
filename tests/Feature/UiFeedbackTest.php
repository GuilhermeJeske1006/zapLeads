<?php

namespace Tests\Feature;

use App\Jobs\SendOutreachDraftJob;
use App\Livewire\Autopilot\AutopilotPanel;
use App\Livewire\Chat\ChatPanel;
use App\Livewire\Handoff\CasesPanel;
use App\Livewire\Leads\OutreachQueue;
use App\Livewire\Leads\PipelineBoard;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\OpportunityTask;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Services\AIService;
use App\Services\Handoff\HandoffService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** What the screens tell the person, and what they ask before doing something that can't be undone. */
class UiFeedbackTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setLocale('pt_BR');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake();
        Notification::fake();

        $this->empresa = $this->empresa();
        $this->channel($this->empresa)->update(['status' => 'connected']);
        $this->actingAs($this->empresa->user);
    }

    public function test_pausing_says_how_many_messages_it_drops_and_confirms_it_happened(): void
    {
        $this->draft($this->lead($this->empresa));
        $this->draft($this->lead($this->empresa));

        Livewire::test(AutopilotPanel::class, ['empresa' => $this->empresa])
            ->assertSee(trans_choice('messages.pause_confirm', 2, ['count' => 2]))
            ->call('pausarOperacao')
            ->assertDispatched('toast', type: 'success', message: __('messages.operation_paused_toast'));
    }

    public function test_pending_items_are_dismissed_one_by_one_or_by_kind_only_for_the_own_empresa(): void
    {
        $first = $this->task($this->empresa, $this->lead($this->empresa));
        $second = $this->task($this->empresa, $this->lead($this->empresa));
        $third = $this->task($this->empresa, $this->lead($this->empresa));
        $other = $this->empresa(['nome' => 'Outra']);
        $foreign = $this->task($other, $this->lead($other));

        $panel = Livewire::test(AutopilotPanel::class, ['empresa' => $this->empresa])
            ->call('dispensarPendencia', $first->id)
            ->assertDispatched('toast', type: 'success');
        $this->assertSame('dismissed', $first->fresh()->status);
        $this->assertSame('open', $second->fresh()->status);

        $panel->call('dispensarPendencia', $foreign->id)->call('dispensarPendencias', 'manual_follow_up');
        $this->assertSame(['dismissed', 'dismissed', 'open'], [$second->fresh()->status, $third->fresh()->status, $foreign->fresh()->status]);
    }

    public function test_opening_my_whatsapp_records_nothing_until_the_person_says_it_was_sent(): void
    {
        $draft = $this->draft($this->lead($this->empresa));

        $queue = Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->set('selecionados', [$draft->id])
            ->call('abriuMeuWhatsApp', $draft->id, 'Oi! Texto revisado.')
            ->assertSet('selecionados', [])
            ->assertSee(__('messages.outreach_confirm_sent'));
        $this->assertSame(['draft', 'Oi! Texto revisado.'], [$draft->fresh()->status, $draft->fresh()->texto_final]);
        $this->assertSame(0, OutreachAttempt::count());

        $queue->call('naoEnviei', $draft->id)->assertSet('abertos', []);
        $this->assertSame('draft', $draft->fresh()->status);

        $queue->call('abriuMeuWhatsApp', $draft->id, 'Oi! Texto revisado.')
            ->call('enviadoPeloMeuWhatsApp', $draft->id, 'Oi! Texto revisado.')
            ->assertSet('abertos', [])
            ->assertDispatched('toast', type: 'success', message: __('messages.outreach_assisted_recorded'));
        $this->assertSame('sent', $draft->fresh()->status);
    }

    public function test_a_batch_leaves_long_messages_and_the_ones_opened_in_my_whatsapp_out(): void
    {
        $short = $this->draft($this->lead($this->empresa));
        $long = $this->draft($this->lead($this->empresa), ['texto_final' => str_repeat('a', 301)]);
        $opened = $this->draft($this->lead($this->empresa));

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->set('abertos', [$opened->id])
            ->set('selecionados', [$short->id, $long->id, $opened->id])
            ->call('aprovarSelecionados')
            ->assertDispatched('toast', type: 'success', message: __('messages.outreach_batch_scheduled', ['count' => 1])
                . ' ' . __('messages.outreach_batch_too_long', ['count' => 1]));

        $this->assertSame(['approved', 'draft', 'draft'], [$short->fresh()->status, $long->fresh()->status, $opened->fresh()->status]);
        Queue::assertPushed(SendOutreachDraftJob::class, 1);
    }

    public function test_skipping_and_turning_auto_send_on_say_what_happened(): void
    {
        $draft = $this->draft($this->lead($this->empresa));

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->assertSee(__('messages.outreach_skip_confirm', ['nome' => $draft->lead->nome]))
            ->call('pular', $draft->id)
            ->assertDispatched('toast', type: 'success', message: __('messages.outreach_skipped_toast'))
            ->call('alternarEnvioAutomatico')
            ->assertDispatched('toast', type: 'success', message: __('messages.outreach_auto_send_on'));

        $this->assertSame('skipped', $draft->fresh()->status);
    }

    public function test_a_blocked_draft_says_what_to_do_next(): void
    {
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Sem Permissão', 'telefone' => '+55 47 99111-2222', 'source' => 'internet']);
        config(['prospecting.require_permission' => true]);
        $this->draft($lead);

        Livewire::test(OutreachQueue::class, ['empresa' => $this->empresa])
            ->assertSee(__('messages.next_record_permission'))
            ->assertSee(__('messages.next_legit_interest'));
    }

    public function test_the_case_actions_confirm_themselves_and_show_what_the_contact_said(): void
    {
        $conversation = $this->empresa->conversations()->create(['telefone' => '+5547933334444']);
        $case = app(HandoffService::class)->open($conversation, 'pedido_humano', 'Pediu uma pessoa.');
        $case->update(['detalhes' => ['dificuldade' => 'Demora para fechar o caixa']]);

        Livewire::test(CasesPanel::class)
            ->assertSee('Demora para fechar o caixa')
            ->assertSee(__('handoff.resolve_confirm', ['protocolo' => $case->protocolo]))
            ->call('take', $case->id)
            ->assertDispatched('toast', type: 'success', message: __('handoff.taken_toast', ['protocolo' => $case->protocolo]))
            ->call('resolve', $case->id)
            ->assertDispatched('toast', type: 'success', message: __('handoff.resolved_toast', ['protocolo' => $case->protocolo]));

        $this->assertSame(HandoffCase::RESOLVIDO, $case->fresh()->status);
    }

    public function test_discarding_on_the_board_waits_for_a_confirmation(): void
    {
        $lead = $this->lead($this->empresa);

        $board = Livewire::test(PipelineBoard::class, ['empresa' => $this->empresa])
            ->call('mover', $lead->id, 0, 'descartado')
            ->assertDispatched('confirmar-etapa', id: $lead->id, status: 'descartado')
            ->call('cancelarMover')
            ->assertSet('revisao', 1);
        $this->assertSame('novo', $lead->fresh()->status);

        $board->call('moverPara', $lead->id, 'descartado');
        $this->assertSame('descartado', $lead->fresh()->status);
    }

    public function test_a_failed_ai_suggestion_is_reported(): void
    {
        $this->mock(AIService::class)->shouldReceive('gerarMensagem')->andReturn('');
        $lead = $this->lead($this->empresa);
        $conversation = $this->empresa->conversations()->create(['telefone' => $lead->telefone, 'lead_id' => $lead->id]);

        Livewire::test(ChatPanel::class)
            ->call('selectConversation', $conversation->id)
            ->call('suggestWithAI')
            ->assertDispatched('toast', type: 'error', message: __('messages.ai_suggestion_failed'));
    }

    public function test_the_opt_in_page_says_to_accept_in_plain_words(): void
    {
        $this->empresa->update(['slug' => 'agenda']);
        auth()->logout();

        $this->post('/autorizar/agenda', ['nome' => 'Ana', 'telefone' => '(47) 99280-1006', 'versao' => config('prospecting.optin_text_version')])
            ->assertSessionHasErrors(['aceite' => __('autonomy.optin_accept_required')]);
    }

    private function draft(Lead $lead, array $attributes = []): OutreachDraft
    {
        return OutreachDraft::create($attributes + [
            'empresa_id'  => $lead->empresa_id,
            'lead_id'     => $lead->id,
            'texto_final' => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?',
            'status'      => 'draft',
        ]);
    }

    private function task(Empresa $empresa, Lead $lead): OpportunityTask
    {
        return OpportunityTask::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'source_key' => "test:{$lead->id}",
            'kind' => 'manual_follow_up', 'dono' => OpportunityTask::DONO_HUMANO, 'status' => 'open', 'due_at' => now(),
        ]);
    }
}
