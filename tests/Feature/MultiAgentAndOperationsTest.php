<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\TenantQuota;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\ObservabilityService;
use App\Services\Operations\UsageLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class MultiAgentAndOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_logs_redact_pii_and_secrets_and_are_immutable(): void
    {
        [$user, $empresa] = $this->userWithEmpresa();

        $log = app(AuditLogger::class)->record(
            action: 'test.sensitive_event',
            actor: $user,
            empresa: $empresa,
            context: [
                'email' => 'cliente@exemplo.com',
                'telefone' => '+55 47 99999-1234',
                'api_key' => 'sk-ant-supersecret123456',
                'nota' => 'Contato joao@teste.com CPF 123.456.789-00 Bearer abc.def.ghi tel (47) 98888-7777',
            ],
        );

        $json = json_encode($log->context);
        $this->assertStringNotContainsString('cliente@exemplo.com', $json);
        $this->assertStringNotContainsString('99999-1234', $json);
        $this->assertStringNotContainsString('sk-ant-supersecret123456', $json);
        $this->assertStringNotContainsString('joao@teste.com', $json);
        $this->assertStringNotContainsString('123.456.789-00', $json);
        $this->assertStringNotContainsString('abc.def.ghi', $json);
        $this->assertStringContainsString('[REDACTED]', $json);

        // AuditLog is immutable.
        $this->expectException(LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    public function test_usage_ledger_is_idempotent_separates_implantation_from_subscription_and_enforces_quotas(): void
    {
        [$user, $empresa] = $this->userWithEmpresa();
        $ledger = app(UsageLedgerService::class);

        TenantQuota::create([
            'empresa_id' => $empresa->id,
            'monthly_agent_runs_limit' => 2,
            'monthly_cost_usd_limit' => 1.00,
        ]);

        // Implantation fee (separate billing_type = implantation) must NOT consume subscription cost limit!
        $imp1 = $ledger->recordImplantation($empresa, 'imp-setup-2026', 250000, 'Implantação inicial', $user);
        $imp2 = $ledger->recordImplantation($empresa, 'imp-setup-2026', 250000, 'Implantação inicial', $user);
        $this->assertSame($imp1->id, $imp2->id);
        $this->assertSame(UsageRecord::BILLING_IMPLANTATION, $imp1->billing_type);

        // Idempotent subscription usage records.
        $r1 = $ledger->record($empresa, 'run-key-1', UsageRecord::METRIC_AGENT_RUN, 1, 0.10);
        $r1Dup = $ledger->record($empresa, 'run-key-1', UsageRecord::METRIC_AGENT_RUN, 1, 0.10);
        $this->assertSame($r1->id, $r1Dup->id);

        // Still under limit (1/2 runs, $0.10/$1.00 subscription — implantation $2500 ignored in monthly quota).
        $check1 = $ledger->checkQuota($empresa, UsageRecord::METRIC_AGENT_RUN);
        $this->assertTrue($check1['allowed']);

        $ledger->record($empresa, 'run-key-2', UsageRecord::METRIC_AGENT_RUN, 1, 0.10);
        $check2 = $ledger->checkQuota($empresa, UsageRecord::METRIC_AGENT_RUN);
        $this->assertFalse($check2['allowed']);
        $this->assertSame('monthly_agent_run_limit_exceeded', $check2['reason']);

        $summary = $ledger->summary($empresa);
        $this->assertEqualsWithDelta(0.20, $summary['subscription']['total_cost_usd'], 0.0001);
        $this->assertSame(250000, $summary['implantation']['fee_cents']);
        $this->assertSame('pending', $summary['implantation']['status']);
    }

    public function test_kill_switch_halts_automation_and_queue_recovery_requeues_failed_jobs(): void
    {
        [$user, $empresa] = $this->userWithEmpresa();
        $killSwitch = app(KillSwitchService::class);
        $this->assertTrue($killSwitch->permitsAutomation($empresa, KillSwitchService::SCOPE_AGENT_ENGINE));

        $killSwitch->haltTenant($empresa, 'Incidente crítico em andamento', $user);
        $this->assertFalse($killSwitch->permitsAutomation($empresa, KillSwitchService::SCOPE_AGENT_ENGINE));

        $killSwitch->resumeTenant($empresa, $user);
        $this->assertTrue($killSwitch->permitsAutomation($empresa, KillSwitchService::SCOPE_AGENT_ENGINE));

        // Queue recovery test with a synthetic failed job row.
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'SyntheticTestJob', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['commandName' => 'SyntheticTestJob', 'command' => 'O:8:"stdClass":0:{}']]),
            'exception' => 'RuntimeException: simulated failure',
            'failed_at' => now(),
        ]);

        $obs = app(ObservabilityService::class);
        $preview = $obs->recoverFailedJobs(limit: 10, dryRun: true, actor: $user);
        $this->assertSame(1, $preview['found']);
        $this->assertSame(0, $preview['retried']);

        $recovered = $obs->recoverFailedJobs(limit: 10, dryRun: false, actor: $user);
        $this->assertSame(1, $recovered['found']);
        $this->assertSame(1, $recovered['retried']);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertTrue(AuditLog::where('action', 'queue.recovery_executed')->exists());
    }

    public function test_role_based_panels_enforce_rbac_for_superadmin_tenant_admin_and_operator(): void
    {
        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();
        Empresa::create([
            'user_id' => $superadmin->id,
            'nome' => 'Empresa Root',
            'slug' => 'empresa-root-' . Str::lower(Str::random(6)),
            'whatsapp' => '+5547999990000',
            'ativo' => true,
        ]);

        [$ownerA, $empresaA] = $this->userWithEmpresa(['nome' => 'Cliente Alpha']);
        $this->userWithEmpresa(['nome' => 'Cliente Beta']);

        $operatorA = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create(['empresa_id' => $empresaA->id, 'user_id' => $operatorA->id, 'role' => EmpresaUser::ROLE_OPERATOR]);

        // 1. Superadmin accesses /admin/operacoes; others get 403.
        $this->actingAs($superadmin)->get('/admin/operacoes')->assertOk()->assertSee('Cliente Beta');
        $this->actingAs($ownerA)->get('/admin/operacoes')->assertForbidden();

        // 2. Tenant owner accesses /operacoes AND can toggle kill switch.
        $this->actingAs($ownerA)->get('/operacoes')->assertOk()->assertSee('Cliente Alpha');
        $this->actingAs($ownerA)->post('/operacoes/kill-switch', ['action' => 'halt', 'reason' => 'Manutenção'])->assertRedirect();
        $this->assertTrue((bool) TenantQuota::where('empresa_id', $empresaA->id)->value('kill_switch_active'));

        // 3. Operator can read /operacoes (200) but is FORBIDDEN from toggling kill switch (403).
        $this->actingAs($operatorA)->get('/operacoes')->assertOk()->assertSee('Cliente Alpha');
        $this->actingAs($operatorA)->post('/operacoes/kill-switch', ['action' => 'resume'])->assertForbidden();
    }

    public function test_backup_verify_cli_checks_sqlite_integrity(): void
    {
        $tmp = sys_get_temp_dir() . '/backup_verify_' . Str::random(8) . '.sqlite';
        try {
            $pdo = new \PDO('sqlite:' . $tmp);
            $pdo->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO sample (name) VALUES ("ok");');
            unset($pdo);

            $this->artisan('operations:manage', ['acao' => 'backup-verify', '--arquivo' => $tmp])
                ->expectsOutputToContain('PRAGMA integrity_check = ok')
                ->assertSuccessful();
        } finally {
            @unlink($tmp);
        }
    }

    public function test_superadmin_can_update_tenant_quotas_and_implantation_with_audit_and_rbac(): void
    {
        [$regularUser, $empresa] = $this->userWithEmpresa();
        [$superadmin] = $this->userWithEmpresa();
        $superadmin->forceFill(['is_master_admin' => true])->save();

        // Non-superadmin blocked
        $this->actingAs($regularUser)
            ->post(route('admin.operations.quotas.update'), [
                'empresa_id' => $empresa->id,
                'monthly_agent_runs_limit' => 500,
                'implantation_status' => 'pending',
            ])
            ->assertForbidden();

        // Superadmin updates quota & implantation (without external payment charging)
        $this->actingAs($superadmin)
            ->post(route('admin.operations.quotas.update'), [
                'empresa_id' => $empresa->id,
                'monthly_agent_runs_limit' => 500,
                'monthly_cost_usd_limit' => 25.50,
                'implantation_fee_cents' => 150000,
                'implantation_status' => 'invoiced',
                'implantation_notes' => 'Implantação fase piloto',
            ])
            ->assertRedirect();

        $quota = TenantQuota::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame(500, $quota->monthly_agent_runs_limit);
        $this->assertEqualsWithDelta(25.50, $quota->monthly_cost_usd_limit, 0.001);
        $this->assertSame(150000, $quota->implantation_fee_cents);
        $this->assertSame('invoiced', $quota->implantation_status);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'superadmin.tenant_quota_updated',
            'empresa_id' => $empresa->id,
            'target_type' => 'tenant_quota',
            'target_id' => $quota->id,
        ]);

        // Tenant operations panel reflects configured limits
        $this->actingAs($regularUser)
            ->get(route('tenant.operations.index'))
            ->assertOk()
            ->assertSee('500 exec.')
            ->assertSee('Faturada')
            ->assertSee('R$ 1.500,00');
    }

    /** @return array{0: User, 1: Empresa} */
    private function userWithEmpresa(array $empresaOverrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(array_merge([
            'user_id' => $user->id,
            'nome' => 'Empresa ' . Str::random(5),
            'slug' => 'empresa-' . Str::lower(Str::random(8)),
            'whatsapp' => '+55479999' . random_int(10000, 99999),
            'ativo' => true,
        ], $empresaOverrides));

        return [$user, $empresa];
    }
}
