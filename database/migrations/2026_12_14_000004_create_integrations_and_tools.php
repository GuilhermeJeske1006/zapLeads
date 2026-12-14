<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Integration Hub, typed tools, agent-tool bindings, tool execution audit and human approvals
 * (docs/PLANO_EVOLUCAO_BOT.md, phase 4). Additive only; existing WhatsApp/prospecting untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('nome', 80);
            $table->string('tipo', 30)->default('http');
            $table->string('base_url', 255);
            $table->string('auth_type', 30)->default('none'); // none | bearer | api_key | basic
            $table->string('auth_header', 60)->nullable();
            $table->text('credentials_encrypted')->nullable();
            $table->string('health_path', 120)->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_ok')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'nome']);
            $table->index(['empresa_id', 'ativo']);
        });

        Schema::create('tools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('description', 300);
            $table->string('handler_type', 30)->default('http'); // http | internal
            $table->json('operation');
            $table->json('input_schema');
            $table->string('risk', 20)->default('read_only'); // read_only | write_safe | write_critical
            $table->boolean('requires_approval')->default(false);
            $table->unsignedSmallInteger('timeout_seconds')->default(15);
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'name']);
            $table->index(['empresa_id', 'ativo']);
        });

        Schema::create('agent_tools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tool_id')->constrained()->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(['agent_id', 'tool_id']);
            $table->index(['empresa_id', 'agent_id']);
        });

        Schema::create('tool_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('agent_run_id')->nullable();
            $table->unsignedBigInteger('tool_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->string('tool_name', 64);
            $table->string('idempotency_key', 120)->nullable();
            $table->string('payload_hash', 64);
            $table->json('input_redacted')->nullable();
            $table->json('output_redacted')->nullable();
            $table->string('status', 30); // succeeded | blocked | waiting_approval | failed | ambiguous
            $table->string('erro', 300)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('latencia_ms')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'idempotency_key']);
            $table->index(['empresa_id', 'created_at']);
            $table->index('agent_run_id');
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tool_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tool_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->string('payload_hash', 64);
            $table->json('payload_snapshot');
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | expired | executed
            $table->timestamp('expires_at');
            $table->unsignedBigInteger('decided_by_user_id')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('tool_runs');
        Schema::dropIfExists('agent_tools');
        Schema::dropIfExists('tools');
        Schema::dropIfExists('integrations');
    }
};
