<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-agent collaboration and operations (docs/PLANO_EVOLUCAO_BOT.md, phase 6).
 * Additive and reversible: introduces structured delegation tracking, brand admin RBAC,
 * immutable redacted audit logs, idempotent usage ledger, and tenant quotas/kill switches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_run_id')->nullable()->after('agent_version_id');
            $table->unsignedTinyInteger('depth')->default(0)->after('parent_run_id');
            $table->string('root_correlation_id', 64)->nullable()->after('correlation_id');
            $table->string('modelo', 80)->nullable()->after('status');
            $table->decimal('custo_usd', 10, 6)->default(0)->after('latencia_ms');

            $table->index('parent_run_id');
            $table->index('root_correlation_id');
        });

        Schema::create('agent_delegations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_run_id')->constrained('agent_runs')->cascadeOnDelete();
            $table->unsignedBigInteger('child_run_id')->nullable();
            $table->unsignedBigInteger('supervisor_agent_id');
            $table->unsignedBigInteger('delegate_agent_id');
            $table->string('correlation_id', 64);
            $table->unsignedTinyInteger('depth')->default(1);
            $table->json('task_payload');
            $table->json('result_payload')->nullable();
            $table->string('status', 30); // succeeded | failed | blocked_cycle | blocked_depth | blocked_unauthorized | blocked_timeout | blocked_budget
            $table->string('erro', 300)->nullable();
            $table->unsignedInteger('latencia_ms')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'created_at']);
            $table->index(['parent_run_id', 'depth']);
            $table->index('correlation_id');
        });

        Schema::create('brand_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('admin'); // admin | viewer
            $table->timestamps();

            $table->unique(['brand_id', 'user_id']);
            $table->index(['user_id', 'role']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_role', 30)->nullable();
            $table->string('action', 80);
            $table->string('target_type', 60)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->json('context')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['empresa_id', 'created_at']);
            $table->index(['brand_id', 'created_at']);
            $table->index(['action', 'created_at']);
            $table->index('correlation_id');
        });

        Schema::create('usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 128);
            $table->string('billing_type', 20)->default('subscription'); // subscription | implantation | overage
            $table->string('metric', 50); // agent_run | delegation | tool_call | workflow_run | implantation_fee
            $table->unsignedBigInteger('quantity')->default(1);
            $table->decimal('unit_cost_usd', 10, 6)->default(0);
            $table->decimal('total_cost_usd', 10, 6)->default(0);
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->string('model', 80)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->string('period_key', 7); // YYYY-MM
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['empresa_id', 'idempotency_key']);
            $table->index(['empresa_id', 'period_key', 'metric']);
            $table->index(['empresa_id', 'billing_type', 'created_at']);
        });

        Schema::create('tenant_quotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('monthly_agent_runs_limit')->nullable();
            $table->unsignedInteger('monthly_delegations_limit')->nullable();
            $table->decimal('monthly_cost_usd_limit', 10, 4)->nullable();
            $table->unsignedInteger('implantation_fee_cents')->default(0);
            $table->string('implantation_status', 20)->default('none'); // none | pending | invoiced | paid | waived
            $table->string('implantation_notes', 255)->nullable();
            $table->boolean('kill_switch_active')->default(false);
            $table->string('kill_switch_reason', 255)->nullable();
            $table->timestamp('kill_switch_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_quotas');
        Schema::dropIfExists('usage_records');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('brand_users');
        Schema::dropIfExists('agent_delegations');

        Schema::table('agent_runs', function (Blueprint $table) {
            $table->dropIndex(['parent_run_id']);
            $table->dropIndex(['root_correlation_id']);
            $table->dropColumn(['parent_run_id', 'depth', 'root_correlation_id', 'modelo', 'custo_usd']);
        });
    }
};
