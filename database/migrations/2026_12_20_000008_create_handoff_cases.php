<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A handover to a person: one case per conversation, problem and occurrence (chave_dedupe), with
 * an opaque protocol the contact can quote on the official number. The conversation points at its
 * open case and the bot stays out of it until the case is resolved or handed back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('handoff_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignId('whatsapp_channel_id')->nullable()->constrained('whatsapp_channels')->nullOnDelete();
            $table->string('motivo', 30);
            $table->string('gravidade', 10)->default('media');
            $table->text('resumo')->nullable();
            $table->unsignedInteger('tentativas')->default(1);
            $table->string('protocolo', 16)->unique();
            $table->string('status', 20)->default('aberto');
            $table->string('chave_dedupe', 120)->unique();
            $table->foreignId('atendente_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assumido_em')->nullable();
            $table->timestamp('encerrado_em')->nullable();
            $table->timestamp('escalado_em')->nullable();
            $table->timestamps();
            $table->index(['empresa_id', 'status']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('handoff_case_id')->nullable()->constrained('handoff_cases')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handoff_case_id');
        });
        Schema::dropIfExists('handoff_cases');
    }
};
