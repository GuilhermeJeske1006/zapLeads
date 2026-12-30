<?php

namespace Tests\Feature;

use App\Jobs\EnrichLeadJob;
use App\Jobs\FindInternetLeadsJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Livewire\Autopilot\AutopilotPanel;
use App\Models\AutomationIncident;
use App\Models\AutopilotRun;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\ProspectingSearch;
use App\Notifications\OperationAlert;
use App\Notifications\OperationDigest;
use App\Services\Autopilot\AutopilotService;
use App\Services\Autopilot\AutopilotSupervisor;
use App\Services\Autopilot\OperationControl;
use App\Services\Autopilot\OperationHealth;
use App\Services\Costs\BudgetExceeded;
use App\Services\Costs\DailyBudget;
use App\Services\Costs\UsageMeter;
use App\Services\Places\PlacesDatabase;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\Providers\GooglePlacesProvider;
use App\Services\Simulator\SimulatorSandbox;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class AutonomousOperationsTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    public function test_health_rejects_missing_credentials_and_detects_stalled_workers(): void
    {
        config(['operations.health_token' => 'probe-secret']);
        $this->getJson('/operations/health')->assertNotFound();
        $this->withToken('probe-secret')->getJson('/operations/health')->assertStatus(503);
        $health = app(OperationHealth::class);
        foreach (['scheduler', 'worker:default', 'worker:enrichment', 'self-test'] as $name) {
            $health->beat($name, ['passed' => true]);
        }
        $this->withToken('probe-secret')->getJson('/operations/health')->assertOk()->assertJsonPath('healthy', true);
        $this->travel(11)->minutes();
        $this->withToken('probe-secret')->getJson('/operations/health')->assertStatus(503)->assertJsonPath('checks.worker:enrichment.healthy', false);
    }

    public function test_human_mode_survives_reload_and_stale_request_cannot_replace_takeover(): void
    {
        $empresa = $this->empresa();
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999991234', 'status' => 'active']);
        $stale = $conversation->fresh();
        $conversation->takeOver();
        $stale->requestHuman();
        $this->assertSame('human', $stale->automation_mode);
        $this->assertFalse($conversation->fresh()->botMayReply());
        $conversation->returnToBot();
        $this->assertTrue($conversation->fresh()->botMayReply());
        $conversation->requestHuman();
        $this->assertFalse($conversation->fresh()->botMayReply());
    }

    public function test_pause_blocks_previously_queued_messages_and_only_changes_its_empresa(): void
    {
        Queue::fake();
        $empresa = $this->empresa(['piloto_ativo' => true]);
        $other = $this->empresa();
        $lead = $this->lead($empresa);
        $draft = OutreachDraft::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => 'approved']);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => $lead->telefone, 'status' => 'active']);
        $message = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi?', 'status' => 'sending']);
        app(OperationControl::class)->pause($empresa);
        $this->assertSame('skipped', $draft->fresh()->status);
        $this->assertNull($other->fresh()->operacao_pausada_at);
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldNotReceive('sendTextMessage');
        (new SendWhatsAppMessageJob($message))->handle($whatsapp);
        $this->assertSame('failed', $message->fresh()->status);
    }

    public function test_duplicate_send_job_does_not_turn_a_sent_draft_into_failure(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        $draft = $this->approached($lead);
        (new SendOutreachDraftJob($draft->id))->handle(app(OutreachService::class));
        $this->assertSame('sent', $draft->fresh()->status);
    }

    public function test_budget_reserves_before_requests_and_keeps_uncertain_cost(): void
    {
        $empresa = $this->empresa(['piloto_ativo' => true, 'piloto_gasto_dia_usd' => 1]);
        $budget = app(DailyBudget::class);
        $budget->reserve($empresa->id, 'acquisition', .75);
        $this->expectException(BudgetExceeded::class);
        $budget->reserve($empresa->id, 'acquisition', .3);
    }

    public function test_paid_usage_replaces_reservation_and_keeps_service_budget_separate(): void
    {
        $empresa = $this->empresa(['piloto_ativo' => true, 'piloto_gasto_dia_usd' => .1, 'piloto_atendimento_dia_usd' => 1]);
        $meter = app(UsageMeter::class);
        $meter->within(['empresa_id' => $empresa->id, 'origem' => 'conversa'], fn () => $meter->paid(.5, fn () => $meter->claude('claude-haiku-4-5', 100, 100)));
        $this->assertDatabaseCount('api_budget_reservations', 0);
        $this->assertDatabaseCount('api_usages', 1);
        $this->assertNotNull(app(DailyBudget::class)->reserve($empresa->id, 'acquisition', .1));
    }

    public function test_failed_paid_call_keeps_reservation_and_prevents_google_request_over_budget(): void
    {
        $empresa = $this->empresa(['piloto_ativo' => true, 'piloto_gasto_dia_usd' => .1]);
        $meter = app(UsageMeter::class);
        try {
            $meter->within(['empresa_id' => $empresa->id], fn () => $meter->paid(.1, fn () => throw new \RuntimeException('timeout')));
        } catch (\RuntimeException) {
        }
        $this->assertDatabaseCount('api_budget_reservations', 1);
        Http::fake();
        try {
            $meter->within(['empresa_id' => $empresa->id], fn () => (new GooglePlacesProvider('test'))->nearbySearch(-26.9, -49, 5000, 'salão'));
            $this->fail('A page over budget is not an empty one.');
        } catch (\App\Services\Prospecting\Providers\PlacesProviderException $e) {
            $this->assertFalse($e->refused());
        }
        Http::assertNothingSent();
    }

    public function test_supervisor_retries_stalled_enrichment_then_escalates_without_touching_other_tenants(): void
    {
        Queue::fake();
        Notification::fake();
        $empresa = $this->empresa(['piloto_ativo' => true]);
        $lead = $this->lead($empresa, ['enrichment_status' => 'pending']);
        $other = $this->lead($this->empresa(), ['enrichment_status' => 'pending']);
        DB::table('leads')->whereIn('id', [$lead->id, $other->id])->update(['updated_at' => now()->subHours(4)]);
        $supervisor = app(AutopilotSupervisor::class);
        $supervisor->supervise($empresa);
        $supervisor->supervise($empresa);
        Queue::assertPushed(EnrichLeadJob::class, 1);
        $this->travel(7)->hours();
        $supervisor->supervise($empresa);
        Queue::assertPushed(EnrichLeadJob::class, 2);
        $this->travel(7)->hours();
        $supervisor->supervise($empresa);
        $this->assertSame('failed', $lead->fresh()->enrichment_status);
        $this->assertSame('pending', $other->fresh()->enrichment_status);
        $this->assertSame(2, AutomationIncident::where('key', 'enrichment:'.$lead->id)->firstOrFail()->attempts);
        Notification::assertSentTo($empresa->user, OperationAlert::class);
    }

    public function test_unknown_delivery_is_reported_without_resending(): void
    {
        Queue::fake();
        Notification::fake();
        $empresa = $this->empresa(['piloto_ativo' => true]);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999991234', 'status' => 'active']);
        $message = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi?', 'status' => 'sending']);
        DB::table('messages')->where('id', $message->id)->update(['created_at' => now()->subHour()]);
        app(AutopilotSupervisor::class)->supervise($empresa);
        $this->assertDatabaseHas('automation_incidents', ['empresa_id' => $empresa->id, 'key' => 'delivery:'.$message->id]);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_runs_record_success_and_failures(): void
    {
        Queue::fake();
        $empresa = $this->empresa(['piloto_ativo' => true]);
        app(AutopilotService::class)->run($empresa);
        $this->assertDatabaseHas('autopilot_runs', ['empresa_id' => $empresa->id, 'status' => 'blocked']);
        $this->assertNotNull(AutopilotRun::first()->finished_at);
        $this->assertNull($empresa->fresh()->piloto_ultimo_sucesso_at);
    }

    public function test_digest_sends_once_per_period_with_tenant_metrics(): void
    {
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 12:00', 'America/Sao_Paulo'));
        $empresa = $this->empresa(['piloto_ativo' => true]);
        $this->artisan('operations:digest')->assertSuccessful();
        $this->artisan('operations:digest')->assertSuccessful();
        Notification::assertSentToTimes($empresa->user, OperationDigest::class, 1);
        $this->assertNotNull($empresa->fresh()->piloto_ultimo_resumo_at);
    }

    public function test_daily_self_test_uses_isolated_database_and_fake_delivery(): void
    {
        Http::preventStrayRequests();
        $empresa = $this->empresa();
        $connection = config('database.default');
        $this->artisan('operations:self-test')->assertSuccessful();
        $this->assertSame($connection, config('database.default'));
        $this->assertDatabaseCount('empresas', 1);
        $this->assertDatabaseHas('empresas', ['id' => $empresa->id]);
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseHas('automation_heartbeats', ['name' => 'self-test']);
        Http::assertNothingSent();
    }

    public function test_panel_activates_all_features_and_emergency_pause_without_affecting_other_empresas(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => 'test', 'places.provider' => 'overture']);
        $this->mock(PlacesDatabase::class)->shouldReceive('exists')->andReturn(true);
        $empresa = $this->empresa();
        $this->channel($empresa);
        $this->actingAs($empresa->user);
        Livewire::test(AutopilotPanel::class, ['empresa' => $empresa])
            ->call('ativarOperacao')->assertHasNoErrors()
            ->assertSee(__('operations.title'))
            ->set('atendimentoDia', '2.5')->set('resumoFrequencia', 'weekly')->call('salvarSupervisao')->assertHasNoErrors()
            ->call('pausarOperacao')->assertHasNoErrors()->assertSee(__('operations.paused'));
        $empresa->refresh();
        $this->assertTrue($empresa->piloto_ativo);
        $this->assertFalse((bool) $empresa->prospeccao_envio_automatico);
        $this->assertTrue((bool) $empresa->bot_ativo);
        $this->assertNotNull($empresa->operacao_pausada_at);
        $this->assertSame('weekly', $empresa->piloto_resumo_frequencia);
        $this->assertEquals(2.5, $empresa->piloto_atendimento_dia_usd);
    }

    public function test_supervisor_recovers_stalled_search_and_generation_with_one_retry_per_window(): void
    {
        Queue::fake();
        Notification::fake();
        $empresa = $this->empresa(['piloto_ativo' => true]);
        $search = ProspectingSearch::create(['empresa_id' => $empresa->id, 'status' => 'running', 'keywords' => ['barbearia'], 'descricao_empresa' => 'Agenda', 'tipo_cliente' => 'barbearia', 'latitude' => -26.9, 'longitude' => -49, 'radius_km' => 5]);
        $draft = OutreachDraft::create(['empresa_id' => $empresa->id, 'lead_id' => $this->lead($empresa)->id, 'status' => 'generating']);
        DB::table('prospecting_searches')->where('id', $search->id)->update(['updated_at' => now()->subHours(4)]);
        DB::table('outreach_drafts')->where('id', $draft->id)->update(['updated_at' => now()->subHours(4)]);
        app(AutopilotSupervisor::class)->supervise($empresa);
        app(AutopilotSupervisor::class)->supervise($empresa);
        Queue::assertPushed(FindInternetLeadsJob::class, 1);
        Queue::assertPushed(GenerateOutreachDraftJob::class, 1);
        $this->assertSame('queued', $search->fresh()->status);
    }

    public function test_schema_can_rollback_and_migrate_again_in_isolated_sandbox(): void
    {
        $sandbox = app(SimulatorSandbox::class);
        $previous = config('simulator.path');
        $directory = sys_get_temp_dir().'/operations-migration-'.Str::uuid();
        config(['simulator.path' => $directory]);
        try {
            $sandbox->create(1);
            $sandbox->run(1, function () {
                $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => 'simulador',
                    '--path' => 'database/migrations/2026_12_11_000001_add_autonomous_operations.php', '--force' => true]));
                $this->assertFalse(Schema::hasTable('autopilot_runs'));
                $this->assertSame(0, Artisan::call('migrate', ['--database' => 'simulador', '--force' => true]));
                $this->assertTrue(Schema::hasTable('autopilot_runs'));
            });
        } finally {
            $sandbox->delete(1);
            File::deleteDirectory($directory);
            config(['simulator.path' => $previous]);
        }
    }

    public function test_failed_daily_check_blocks_acquisition_until_a_fresh_pass(): void
    {
        $empresa = $this->empresa(['piloto_ativo' => true]);
        app(OperationHealth::class)->beat('self-test', ['passed' => false]);
        $this->assertContains('autoteste', app(AutopilotService::class)->blockers($empresa));
        app(OperationHealth::class)->beat('self-test', ['passed' => true]);
        $this->assertNotContains('autoteste', app(AutopilotService::class)->blockers($empresa));
        $this->travel(27)->hours();
        $this->assertContains('autoteste', app(AutopilotService::class)->blockers($empresa));
    }
}
