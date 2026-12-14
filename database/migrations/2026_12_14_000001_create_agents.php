<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configurable agents (docs/PLANO_EVOLUCAO_BOT.md, phase 3). Additive only: nothing reads these
 * tables unless AGENT_ENGINE_ENABLED and empresas.agent_engine_ativo are both on, so the legacy
 * bot is untouched by default and rolling back is turning the flag off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('nome', 80);
            // "atendimento" answers contacts that are not prospects; prospecting stays on the legacy flow.
            $table->string('tipo', 30)->default('atendimento');
            $table->boolean('ativo')->default(true);
            // No foreign key: versions reference the agent, and the agent points at the live one.
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'tipo', 'ativo']);
        });

        Schema::create('agent_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            // Repeated from the agent so every read can be checked against the tenant on its own.
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('versao');
            $table->string('status', 20)->default('draft'); // draft | published | archived
            $table->json('config');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['agent_id', 'versao']);
        });

        Schema::create('agent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('agent_version_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->uuid('correlation_id');
            $table->string('status', 20); // running | succeeded | failed | fallback
            $table->boolean('handoff')->default(false);
            $table->string('erro', 300)->nullable();
            $table->unsignedInteger('latencia_ms')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'created_at']);
            $table->index('conversation_id');
            $table->unique('correlation_id');
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->boolean('agent_engine_ativo')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('agent_engine_ativo');
        });
        Schema::dropIfExists('agent_runs');
        Schema::dropIfExists('agent_versions');
        Schema::dropIfExists('agents');
    }
};
