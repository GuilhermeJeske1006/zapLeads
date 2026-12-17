<?php

namespace Tests\Feature;

use App\Jobs\FindInternetLeadsJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\RunAutopilotJob;
use App\Jobs\SendOutreachDraftJob;
use App\Livewire\Autopilot\AutopilotPanel;
use App\Models\ApiUsage;
use App\Models\AutopilotEvent;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\ProspectingSearch;
use App\Services\Autopilot\AutopilotService;
use App\Services\Places\PlacesDatabase;
use App\Services\Prospecting\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class AutopilotTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake();
        config(['services.anthropic.key' => 'test', 'places.provider' => 'overture']);
        $this->mock(PlacesDatabase::class)->shouldReceive('exists')->andReturn(true);

        $this->empresa = $this->empresa(['piloto_ativo' => true, 'piloto_abordagens_dia' => 3]);
        $this->channel($this->empresa);
    }

    public function test_disconnected_channels_block_activation_and_acquisition(): void
    {
        $this->empresa->whatsappChannels()->update(['status' => 'disconnected']);
        $this->assertContains('canal', $this->autopilot()->blockers($this->empresa->fresh()));
        $this->run_();
        Queue::assertNotPushed(FindInternetLeadsJob::class);
        try {
            app(\App\Services\Autopilot\OperationControl::class)->activate($this->empresa);
            $this->fail('Canal desconectado não pode ativar operação completa.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('operation', $exception->errors());
        }
    }

    public function test_a_connected_channel_allows_operation_when_another_is_disconnected(): void
    {
        $this->empresa->whatsappChannels()->update(['status' => 'disconnected']);
        $connected = $this->channel($this->empresa);
        $connected->update(['status' => 'connected']);

        $this->assertNotContains('canal', $this->autopilot()->blockers($this->empresa->fresh()));
        app(\App\Services\Autopilot\OperationControl::class)->activate($this->empresa);
        $this->assertTrue($this->empresa->fresh()->piloto_ativo);
        Queue::assertPushed(RunAutopilotJob::class);
    }

    public function test_queues_the_best_qualified_leads_up_to_the_daily_limit(): void
    {
        $low = $this->lead($this->empresa, ['lead_score' => 10]);
        $best = $this->lead($this->empresa, ['lead_score' => 95]);
        $second = $this->lead($this->empresa, ['lead_score' => 90]);
        $third = $this->lead($this->empresa, ['lead_score' => 80]);
        $this->lead($this->empresa, ['lead_score' => 99, 'ai_insights' => ['match_score' => 20]]); // doesn't fit
        $this->lead($this->empresa, ['lead_score' => 99, 'opted_out_at' => now()]);
        $this->lead($this->empresa, ['lead_score' => 99, 'enrichment_status' => 'pending']);
        $this->lead($this->empresa, ['lead_score' => 99, 'source' => 'catalog']);

        $this->run_();
        $this->run_(); // the day's quota is spent: nothing more

        $this->assertEqualsCanonicalizing([$best->id, $second->id, $third->id], $this->empresa->outreachDrafts()->pluck('lead_id')->all());
        $this->assertNotContains($low->id, $this->empresa->outreachDrafts()->pluck('lead_id')->all());
        Queue::assertPushed(GenerateOutreachDraftJob::class, 3);
    }

    public function test_daily_target_is_capped_by_the_sum_of_usable_channel_limits(): void
    {
        $this->empresa->update(['piloto_abordagens_dia' => 10]);
        $this->empresa->whatsappChannels()->update(['limite_diario_prospeccao' => 1]);
        $second = $this->channel($this->empresa);
        $second->update(['limite_diario_prospeccao' => 2]);
        $disconnected = $this->channel($this->empresa);
        $disconnected->update(['status' => 'disconnected', 'limite_diario_prospeccao' => 100]);
        $paused = $this->channel($this->empresa);
        $paused->update(['prospeccao_pausada_em' => now(), 'limite_diario_prospeccao' => 100]);
        foreach (range(1, 6) as $n) {
            $this->lead($this->empresa);
        }

        $this->run_();
        $this->run_();

        Queue::assertPushed(GenerateOutreachDraftJob::class, 3);
        $this->assertDatabaseCount('outreach_drafts', 3);
    }

    public function test_no_new_first_contacts_are_queued_when_followups_fill_daily_capacity(): void
    {
        $channel = $this->empresa->whatsappChannels()->first();
        $channel->update(['limite_diario_prospeccao' => 1]);
        OutreachDraft::create([
            'empresa_id' => $this->empresa->id,
            'lead_id' => $this->lead($this->empresa)->id,
            'whatsapp_channel_id' => $channel->id,
            'status' => 'approved', 'etapa' => 1, 'scheduled_for' => now()->addHour(),
        ]);
        $this->lead($this->empresa);

        $this->run_();

        Queue::assertNotPushed(GenerateOutreachDraftJob::class);
    }

    public function test_never_approaches_a_number_the_empresa_already_knows(): void
    {
        $this->lead($this->empresa, ['telefone' => '+5547999990001', 'status' => 'respondeu']);
        $this->lead($this->empresa, ['telefone' => '+5547999990001']); // same owner, another branch
        $this->lead($this->empresa, ['telefone' => '+5547999990002', 'source' => 'internal']);
        $this->lead($this->empresa, ['telefone' => '+5547999990002']); // already a customer of the catalog
        $this->lead($this->empresa, ['telefone' => '+5547999990003']);
        Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547999990003', 'status' => 'active']);
        $first = $this->lead($this->empresa, ['telefone' => '+5547999990004', 'lead_score' => 90]);
        $this->lead($this->empresa, ['telefone' => '+5547999990004']); // twice in the same round

        $this->run_();

        $this->assertSame([$first->id], $this->empresa->outreachDrafts()->pluck('lead_id')->all());
    }

    public function test_auto_send_does_not_pile_up_a_backlog(): void
    {
        $this->empresa->update(['prospeccao_envio_automatico' => true]);
        foreach (range(1, 6) as $i) {
            $this->lead($this->empresa);
        }
        $this->run_();
        $this->empresa->outreachDrafts()->update(['status' => 'approved']);
        $this->travel(1)->days();

        $this->run_();

        $this->assertSame(3, $this->empresa->outreachDrafts()->count());
    }

    public function test_an_approved_message_is_dropped_if_the_lead_wrote_or_was_discarded_meanwhile(): void
    {
        $draft = fn (Lead $lead) => OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'status' => 'approved', 'texto_final' => 'Oi?']);
        $discarded = $draft($this->lead($this->empresa, ['status' => 'descartado']));
        $wrote = $this->lead($this->empresa);
        $answered = $draft($wrote);
        $this->travel(1)->hours();
        Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => $wrote->telefone_e164, 'status' => 'active', 'last_inbound_at' => now()]);

        foreach ([$discarded, $answered] as $approved) {
            (new SendOutreachDraftJob($approved->id))->handle(app(OutreachService::class));
            $this->assertSame(['failed', 'lead_moved'], [$approved->fresh()->status, $approved->fresh()->erro]);
        }
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_a_review_queue_nobody_reads_stops_growing(): void
    {
        foreach (range(1, 6) as $i) {
            $this->lead($this->empresa);
        }
        $this->run_();
        $this->travel(1)->days();

        $this->run_();

        $this->assertSame(3, $this->empresa->outreachDrafts()->count());
        $this->assertSame(1, AutopilotEvent::where('tipo', 'review_full')->count());
    }

    public function test_nothing_new_on_sunday_or_over_the_budget(): void
    {
        $this->lead($this->empresa);
        $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00', 'America/Sao_Paulo')->utc());
        $this->run_();
        $this->assertSame(0, $this->empresa->outreachDrafts()->count());

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00', 'America/Sao_Paulo')->utc());
        ApiUsage::create(['empresa_id' => $this->empresa->id, 'origem' => 'busca', 'servico' => 'claude', 'sku' => 'x', 'quantidade' => 1, 'custo_usd' => 2.5]);
        $this->run_();
        $this->run_();

        $this->assertSame(0, $this->empresa->outreachDrafts()->count());
        $this->assertSame(1, AutopilotEvent::where('tipo', 'budget')->count());
    }

    public function test_blockers_stop_the_round_and_are_logged_once(): void
    {
        $this->lead($this->empresa);
        $this->empresa->whatsappChannels()->update(['prospeccao_pausada_em' => now()]);

        $this->run_();
        $this->run_();

        $this->assertSame(['canal_pausado'], $this->autopilot()->blockers($this->empresa->fresh()));
        $this->assertSame(0, $this->empresa->outreachDrafts()->count());
        $this->assertSame(1, AutopilotEvent::where('tipo', 'blocked')->count());
        Queue::assertNotPushed(FindInternetLeadsJob::class);
    }

    public function test_searches_when_the_stock_is_low_rotating_type_and_radius(): void
    {
        $this->run_();
        $first = ProspectingSearch::sole();
        $this->assertSame('barbearias', $first->tipo_cliente);
        $this->assertEquals(5, $first->radius_km);
        $this->assertTrue($first->filtros['apenas_novos']);
        Queue::assertPushed(FindInternetLeadsJob::class, fn ($job) => $job->searchId === $first->id);

        $this->run_(); // one is running
        $this->assertSame(1, ProspectingSearch::count());

        // Brought nothing new: the other type; the daily limit (2) then holds.
        $first->update(['status' => 'done', 'stage' => 'done', 'results_count' => 0]);
        $this->run_();
        $second = ProspectingSearch::latest('id')->first();
        $this->assertSame('salões de beleza', $second->tipo_cliente);

        $second->update(['status' => 'done', 'stage' => 'done', 'results_count' => 0]);
        $this->run_();
        $this->assertSame(2, ProspectingSearch::count());

        // Next day both are used up at 5 km: the radius doubles.
        $this->travel(1)->days();
        $this->run_();
        $this->assertEquals(10, ProspectingSearch::latest('id')->first()->radius_km);
    }

    public function test_the_capped_radius_runs_out_instead_of_repeating(): void
    {
        $this->empresa->update(['raio_atendimento' => 60, 'tipo_cliente_alvo' => 'barbearias']);

        $this->run_();
        $search = ProspectingSearch::sole();
        $this->assertEquals(50, $search->radius_km);
        $search->update(['status' => 'done', 'stage' => 'done', 'results_count' => 0]);

        $this->run_();

        $this->assertSame(1, ProspectingSearch::count());
        $this->assertSame(1, AutopilotEvent::where('tipo', 'exhausted')->count());
    }

    public function test_no_search_with_enough_leads_waiting(): void
    {
        $this->empresa->update(['prospeccao_envio_automatico' => true]);
        foreach (range(1, 6) as $i) {
            $this->lead($this->empresa);
        }

        $this->run_();

        Queue::assertNotPushed(FindInternetLeadsJob::class);
    }

    public function test_without_authorized_stock_it_neither_searches_nor_approaches(): void
    {
        config(['prospecting.require_permission' => true]);
        foreach (range(1, 4) as $i) {
            $lead = $this->lead($this->empresa);
            \App\Models\ContactPermission::where('telefone_e164', $lead->telefone_e164)->delete();
        }

        $funnel = $this->autopilot()->selectionFunnel($this->empresa);
        $this->assertSame([4, 0], [$funnel['contactable'], $funnel['authorized']]);

        $this->run_();
        $this->run_();

        Queue::assertNotPushed(FindInternetLeadsJob::class);
        $this->assertSame(0, $this->empresa->outreachDrafts()->count());
        $this->assertSame(1, AutopilotEvent::where('tipo', 'permission_stock_empty')->count());
        $this->assertSame(4, AutopilotEvent::where('tipo', 'permission_stock_empty')->sole()->dados['total']);
    }

    public function test_command_queues_only_empresas_with_the_autopilot_on(): void
    {
        $this->empresa(['piloto_ativo' => false]);

        $this->artisan('autopilot:run')->assertSuccessful();

        Queue::assertPushed(RunAutopilotJob::class, 1);
    }

    public function test_panel_turns_on_only_without_blockers_and_saves_settings(): void
    {
        $this->empresa->update(['piloto_ativo' => false]);
        $this->actingAs($this->empresa->user);
        $this->get('/piloto')->assertOk()->assertSee(__('messages.autopilot_off'));

        $panel = Livewire::test(AutopilotPanel::class, ['empresa' => $this->empresa])
            ->call('alternarPiloto');
        $this->assertTrue($this->empresa->fresh()->piloto_ativo);
        Queue::assertPushed(RunAutopilotJob::class);

        $panel->set('agendaAtiva', true)->set('agendaDias', ['5', '1'])->set('agendaFim', '08:00')->call('salvarAgenda')->assertHasErrors('agendaFim')
            ->set('agendaFim', '17:00')->call('salvarAgenda')->assertHasNoErrors()
            ->set('abordagensDia', 500)->call('salvarLimites')->assertHasErrors('abordagensDia')
            ->call('gerarLinkAgenda');

        $empresa = $this->empresa->fresh();
        $this->assertSame([1, 5], $empresa->agenda_dias);
        $this->assertSame(40, strlen($empresa->agenda_token));

        $empresa->whatsappChannels()->delete();
        $empresa->update(['piloto_ativo' => false]);
        Livewire::test(AutopilotPanel::class, ['empresa' => $empresa])->call('alternarPiloto');
        $this->assertFalse($empresa->fresh()->piloto_ativo);
    }

    public function test_panel_cannot_touch_another_empresas_meeting(): void
    {
        $other = $this->empresa();
        $meeting = $other->meetings()->create(['lead_id' => $this->lead($other)->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
        $this->actingAs($this->empresa->user);

        Livewire::test(AutopilotPanel::class, ['empresa' => $this->empresa])->call('cancelarReuniao', $meeting->id);

        $this->assertSame('scheduled', $meeting->fresh()->status);
    }

    private function run_(): void
    {
        $this->autopilot()->run($this->empresa->fresh());
    }

    private function autopilot(): AutopilotService
    {
        return app(AutopilotService::class);
    }
}
