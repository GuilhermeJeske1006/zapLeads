<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where each lead is in the journey to a meeting (LeadJourney), the bot's last conversation stage
 * and the bot-owned next actions (journey:run). The funnel `status` stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('jornada_estado', 30)->nullable();
            $table->string('jornada_motivo', 60)->nullable();
            $table->timestamp('jornada_desde')->nullable();
            $table->string('proxima_acao', 40)->nullable();
            $table->timestamp('proxima_acao_em')->nullable();
            $table->index(['empresa_id', 'jornada_estado']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('etapa_bot', 20)->nullable();
        });

        Schema::table('opportunity_tasks', function (Blueprint $table) {
            $table->string('dono', 10)->default('humano');
            $table->json('payload')->nullable();
            $table->unsignedSmallInteger('tentativas')->default(0);
            $table->timestamp('bloqueado_ate')->nullable();
            $table->unsignedInteger('versao')->default(1);
            $table->index(['dono', 'status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('opportunity_tasks', function (Blueprint $table) {
            $table->dropIndex(['dono', 'status', 'due_at']);
            $table->dropColumn(['dono', 'payload', 'tentativas', 'bloqueado_ate', 'versao']);
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('etapa_bot');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'jornada_estado']);
            $table->dropColumn(['jornada_estado', 'jornada_motivo', 'jornada_desde', 'proxima_acao', 'proxima_acao_em']);
        });
    }
};
