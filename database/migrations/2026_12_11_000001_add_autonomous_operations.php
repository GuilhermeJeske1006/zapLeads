<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->timestamp('piloto_ativado_at')->nullable();
            $table->timestamp('piloto_ultimo_sucesso_at')->nullable();
            $table->timestamp('operacao_pausada_at')->nullable();
            $table->timestamp('piloto_ultimo_resumo_at')->nullable();
            $table->string('piloto_resumo_frequencia', 10)->default('daily');
            $table->decimal('piloto_atendimento_dia_usd', 8, 2)->default(1);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('automation_mode', 20)->default('bot')->index();
            $table->timestamp('human_requested_at')->nullable();
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('outreach_draft_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        Schema::create('autopilot_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('running');
            $table->json('details')->nullable();
            $table->string('error_class')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['empresa_id', 'started_at']);
        });

        Schema::create('automation_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('key', 120);
            $table->string('severity', 20)->default('warning');
            $table->json('details')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamp('last_alerted_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['empresa_id', 'key']);
        });

        Schema::create('automation_heartbeats', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->timestamp('seen_at');
            $table->json('details')->nullable();
        });

        Schema::create('api_budget_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('bucket', 20);
            $table->decimal('amount_usd', 14, 8);
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->index(['empresa_id', 'bucket', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_budget_reservations');
        Schema::dropIfExists('automation_heartbeats');
        Schema::dropIfExists('automation_incidents');
        Schema::dropIfExists('autopilot_runs');
        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique(['outreach_draft_id']);
            $table->dropConstrainedForeignId('outreach_draft_id');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['automation_mode']);
            $table->dropColumn(['automation_mode', 'human_requested_at']);
        });
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn([
                'piloto_ativado_at', 'piloto_ultimo_sucesso_at', 'operacao_pausada_at',
                'piloto_ultimo_resumo_at', 'piloto_resumo_frequencia', 'piloto_atendimento_dia_usd',
            ]);
        });
    }
};
