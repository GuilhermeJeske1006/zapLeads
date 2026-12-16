<?php

namespace Tests\Feature;

use App\Jobs\EnrichLeadJob;
use App\Jobs\FindInternetLeadsJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Livewire\Leads\LeadDossier;
use App\Livewire\Leads\OutreachQueue;
use App\Livewire\Prospecting\ProspectingWizard;
use App\Models\AgencyProject;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\ProspectingSearch;
use App\Services\AIService;
use App\Services\Costs\BudgetExceeded;
use App\Services\Costs\DailyBudget;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Operations\KillSwitchService;
use App\Services\Prospecting\OutboundMessagePolicy;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ProspectingService;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class ManualProspectingWhilePausedTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        app()->setLocale('pt_BR');
    }

    public function test_manual_search_and_enrichment_work_when_operation_is_paused_killed_or_under_agency_project(): void
    {
        $empresa = $this->empresa([
            'piloto_ativo' => true,
            'operacao_pausada_at' => now(),
            'descricao_empresa' => 'Sistema completo de gestão para clínicas e salões.',
            'tipo_cliente_alvo' => 'Clínicas de estética',
        ]);
        AgencyProject::create(['empresa_id' => $empresa->id, 'status' => AgencyProject::DRAFT]);
        app(KillSwitchService::class)->haltTenant($empresa, 'pausa teste');
        app(KillSwitchService::class)->haltGlobal(KillSwitchService::SCOPE_PROSPECTING, 'pausa global teste');

        Livewire::actingAs($empresa->user)
            ->test(ProspectingWizard::class, ['empresa' => $empresa])
            ->assertSee(__('prospecting.manual_active_while_paused'))
            ->call('buscar')
            ->assertHasNoErrors()
            ->assertSet('passo', 'resultados');

        $search = ProspectingSearch::sole();
        $this->assertTrue($search->isManual());

        $service = Mockery::mock(ProspectingService::class);
        $service->shouldReceive('run')->once()->withArgs(fn (ProspectingSearch $s) => $s->id === $search->id);
        (new FindInternetLeadsJob($search->id))->handle($service);

        $lead = $this->lead($empresa, ['prospecting_search_id' => $search->id]);
        $enrichment = Mockery::mock(LeadEnrichmentService::class);
        $enrichment->shouldReceive('enrich')->once()->with($lead->id ? Mockery::on(fn (Lead $l) => $l->id === $lead->id) : Mockery::any(), $search->id, false, false, true);
        (new EnrichLeadJob($lead->id, $search->id, manual: true))->handle($enrichment);

        // Re-running a previous autopilot search manually clears the piloto flag and runs.
        $autoSearch = ProspectingSearch::create([
            'empresa_id' => $empresa->id,
            'descricao_empresa' => $empresa->descricao_empresa,
            'tipo_cliente' => 'Clínicas de estética',
            'latitude' => -26.9194,
            'longitude' => -49.0661,
            'radius_km' => 5,
            'filtros' => ['so_whatsapp' => true, 'piloto' => true, 'apenas_novos' => true],
            'keywords' => [],
            'status' => 'done',
        ]);

        Livewire::actingAs($empresa->user)
            ->test(ProspectingWizard::class, ['empresa' => $empresa])
            ->call('buscarDeNovo', $autoSearch->id)
            ->assertSet('passo', 'resultados');

        $rerun = ProspectingSearch::latest('id')->first();
        $this->assertNotSame($autoSearch->id, $rerun->id);
        $this->assertTrue($rerun->isManual());

        app(KillSwitchService::class)->resumeGlobal(KillSwitchService::SCOPE_PROSPECTING);
    }

    public function test_automatic_search_and_enrichment_stay_blocked_when_operation_is_paused(): void
    {
        $empresa = $this->empresa([
            'piloto_ativo' => true,
            'operacao_pausada_at' => now(),
        ]);

        $autoSearch = ProspectingSearch::create([
            'empresa_id' => $empresa->id,
            'descricao_empresa' => $empresa->descricao_empresa,
            'tipo_cliente' => 'Clínicas de estética',
            'latitude' => -26.9194,
            'longitude' => -49.0661,
            'radius_km' => 5,
            'filtros' => ['so_whatsapp' => true, 'piloto' => true, 'apenas_novos' => true],
            'keywords' => [],
            'status' => 'queued',
        ]);
        $this->assertFalse($autoSearch->isManual());

        $service = Mockery::mock(ProspectingService::class);
        $service->shouldNotReceive('run');
        (new FindInternetLeadsJob($autoSearch->id))->handle($service);
        $this->assertSame('failed', $autoSearch->fresh()->status);
        $this->assertSame('operations.paused', $autoSearch->fresh()->error);

        $lead = $this->lead($empresa, ['prospecting_search_id' => $autoSearch->id]);
        $enrichment = Mockery::mock(LeadEnrichmentService::class);
        $enrichment->shouldNotReceive('enrich');
        (new EnrichLeadJob($lead->id, $autoSearch->id))->handle($enrichment);
    }

    public function test_manual_outreach_full_flow_works_while_paused_killed_and_under_agency_project(): void
    {
        $empresa = $this->empresa([
            'piloto_ativo' => true,
            'prospeccao_envio_automatico' => true,
            'operacao_pausada_at' => now(),
        ]);
        $this->channel($empresa);
        AgencyProject::create(['empresa_id' => $empresa->id, 'status' => AgencyProject::DRAFT]);
        app(KillSwitchService::class)->haltTenant($empresa, 'pausa teste');

        $search = ProspectingSearch::create([
            'empresa_id' => $empresa->id,
            'descricao_empresa' => $empresa->descricao_empresa,
            'tipo_cliente' => 'Clínicas',
            'latitude' => -26.9194,
            'longitude' => -49.0661,
            'radius_km' => 5,
            'filtros' => ['so_whatsapp' => true],
            'keywords' => ['clínica'],
            'status' => 'done',
            'stage' => 'done',
        ]);
        $lead = $this->lead($empresa, ['prospecting_search_id' => $search->id]);

        // 1. User ticks lead and generates outreach from ProspectingWizard.
        Livewire::actingAs($empresa->user)
            ->test(ProspectingWizard::class, ['empresa' => $empresa, 'searchId' => $search->id, 'passo' => 'resultados'])
            ->set('selecionados', [$lead->id])
            ->call('gerarAbordagens')
            ->assertSet('passo', 'abordagens');

        $draft = OutreachDraft::sole();
        $this->assertTrue($draft->manual);
        $this->assertSame('generating', $draft->status);

        // 2. Draft generation succeeds and stays in 'draft' for human review (does NOT auto-approve while paused).
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('gerarAbordagem')->once()->andReturn([
            'dor_hipotese' => 'Agendamento manual pelo WhatsApp.',
            'variantes' => [
                ['angulo' => 'observacao', 'mensagem' => 'Oi! Vi a clínica de vocês aqui em Blumenau. Posso te mandar uma ideia rápida?', 'gancho_usado' => 'Blumenau'],
            ],
        ]);
        $this->app->instance(AIService::class, $ai);

        (new GenerateOutreachDraftJob($draft->id))->handle(app(OutreachService::class));
        $draft->refresh();
        $this->assertSame('draft', $draft->status);

        // 3. OutreachQueue shows the draft as ready to send (not blocked) and allows API approval.
        Livewire::actingAs($empresa->user)
            ->test(OutreachQueue::class, ['empresa' => $empresa])
            ->assertDontSee(__('operations.paused'))
            ->assertDontSee(__('operations.project_operation_blocked'))
            ->call('enviarPelaApi', $draft->id, $draft->texto_final);

        $draft->refresh();
        $this->assertSame('approved', $draft->status);
        $this->assertTrue($draft->manual);

        // 4. SendOutreachDraftJob + SendWhatsAppMessageJob deliver through WhatsAppService and OutboundMessagePolicy.
        $draft->update(['scheduled_for' => now()->subMinute()]);
        $provider = Mockery::mock(WhatsAppProvider::class);
        $provider->shouldReceive('sendText')->once()->andReturn(['id' => 'wuz-manual-1', 'status' => 'sent']);
        $this->app->instance(WhatsAppProvider::class, $provider);

        (new SendOutreachDraftJob($draft->id))->handle(app(OutreachService::class));
        $draft->refresh();
        $this->assertSame('sent', $draft->status);

        $message = $lead->conversations()->sole()->messages()->sole();
        $this->assertNull(app(OutboundMessagePolicy::class)->reason($message, $empresa->id, $lead->telefone_e164));

        (new SendWhatsAppMessageJob($message, $draft->id))->handle(app(WhatsAppService::class));
        $this->assertSame('sent', $message->fresh()->status);
    }

    public function test_manual_assisted_send_and_lead_dossier_work_while_paused(): void
    {
        $empresa = $this->empresa(['operacao_pausada_at' => now()]);
        AgencyProject::create(['empresa_id' => $empresa->id, 'status' => AgencyProject::DRAFT]);
        $lead = $this->lead($empresa);

        Livewire::actingAs($empresa->user)
            ->test(LeadDossier::class, ['empresa' => $empresa])
            ->call('abrir', $lead->id)
            ->assertDontSee(__('operations.paused'))
            ->assertDontSee(__('operations.project_operation_blocked'))
            ->call('buscarContatos')
            ->call('gerarAbordagem');

        Queue::assertPushed(EnrichLeadJob::class, fn (EnrichLeadJob $job) => $job->leadId === $lead->id && $job->manual);

        $draft = OutreachDraft::sole();
        $draft->update(['status' => 'draft', 'texto_final' => 'Oi, tudo bem?']);

        Livewire::actingAs($empresa->user)
            ->test(OutreachQueue::class, ['empresa' => $empresa])
            ->call('enviadoPeloMeuWhatsApp', $draft->id, 'Oi, tudo bem?');

        $this->assertSame('sent', $draft->fresh()->status);
    }

    public function test_automatic_outreach_and_budget_remain_blocked_when_paused(): void
    {
        $empresa = $this->empresa([
            'piloto_ativo' => true,
            'operacao_pausada_at' => now(),
            'piloto_gasto_dia_usd' => 5,
        ]);
        $lead = $this->lead($empresa);

        // Automatic request() is still refused when paused.
        try {
            app(OutreachService::class)->request($lead);
            $this->fail('Automatic outreach should be blocked while paused.');
        } catch (OutreachException $e) {
            $this->assertSame('operation_paused', $e->reason);
        }

        // DailyBudget blocks automatic reservations while paused, but allows manual ones within budget.
        $budget = app(DailyBudget::class);
        $this->assertNotNull($budget->reserve($empresa->id, 'acquisition', 0.25, allowPaused: true));

        $this->expectException(BudgetExceeded::class);
        $budget->reserve($empresa->id, 'acquisition', 0.25);
    }
}
