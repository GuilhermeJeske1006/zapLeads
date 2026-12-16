<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned workflows, tenant-scoped knowledge bases, clonable solution templates and typed custom
 * fields (docs/PLANO_EVOLUCAO_BOT.md, phase 5). Additive only; existing flows untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('nome', 100);
            $table->string('slug', 64);
            $table->string('trigger_type', 40)->default('message.received');
            $table->boolean('ativo')->default(true);
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'slug']);
            $table->index(['empresa_id', 'trigger_type', 'ativo']);
        });

        Schema::create('workflow_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_id')->constrained()->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('versao');
            $table->string('status', 20)->default('draft'); // draft | published | archived
            $table->json('definition');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['workflow_id', 'versao']);
        });

        Schema::create('workflow_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workflow_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workflow_version_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->uuid('correlation_id')->unique();
            // running | waiting | waiting_approval | waiting_human | succeeded | failed | cancelled
            $table->string('status', 30)->default('running');
            $table->string('current_step_id', 64)->nullable();
            $table->unsignedInteger('steps_executed')->default(0);
            $table->json('state')->nullable();
            $table->json('checkpoints')->nullable();
            $table->timestamp('resume_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('erro', 300)->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'status', 'resume_at']);
            $table->index(['conversation_id', 'status']);
        });

        Schema::create('knowledge_bases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('nome', 100);
            $table->string('descricao', 300)->nullable();
            $table->unsignedSmallInteger('retention_days')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nome']);
            $table->index(['empresa_id', 'ativo']);
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('knowledge_base_id')->constrained()->cascadeOnDelete();
            $table->string('titulo', 150);
            $table->string('source_ref', 255)->nullable();
            $table->longText('content');
            $table->string('content_hash', 64);
            $table->string('status', 20)->default('indexed'); // pending | indexed | deleted
            $table->timestamp('indexed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'knowledge_base_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('document_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('knowledge_base_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->text('content');
            $table->text('tokens_normalized');
            $table->string('source_ref', 255);
            $table->timestamps();

            $table->unique(['document_id', 'chunk_index']);
            $table->index(['empresa_id', 'knowledge_base_id']);
        });

        Schema::create('solution_templates', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('nome', 100);
            $table->string('descricao', 300)->nullable();
            $table->unsignedInteger('versao')->default(1);
            $table->json('config');
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('custom_field_definitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type', 30); // lead | conversation
            $table->string('key', 64);
            $table->string('label', 100);
            $table->string('field_type', 20); // string | integer | number | boolean | enum | date
            $table->json('options')->nullable();
            $table->boolean('required')->default(false);
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'entity_type', 'key']);
        });

        Schema::create('custom_field_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('entity_type', 30);
            $table->unsignedBigInteger('entity_id');
            $table->string('field_key', 64);
            $table->json('value_json')->nullable();
            $table->timestamps();

            // Named: the generated name passes MySQL's 64 characters.
            $table->unique(['empresa_id', 'entity_type', 'entity_id', 'field_key'], 'cfv_unique');
            $table->index(['empresa_id', 'entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_field_values');
        Schema::dropIfExists('custom_field_definitions');
        Schema::dropIfExists('solution_templates');
        Schema::dropIfExists('document_chunks');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('knowledge_bases');
        Schema::dropIfExists('workflow_runs');
        Schema::dropIfExists('workflow_versions');
        Schema::dropIfExists('workflows');
    }
};
