<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One commercial number is responsible for each lead until a recorded transfer: a number that is
 * down delays the work, it never hands the contact to another number. The first message to a
 * number is unique in the database (primeiro_contato_chave), not only in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->foreignId('canal_responsavel_id')->nullable()->constrained('whatsapp_channels')->nullOnDelete();
            $table->timestamp('atribuido_em')->nullable();
        });

        Schema::create('lead_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_channel_id')->nullable()->constrained('whatsapp_channels')->nullOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->string('motivo', 30);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('encerrado_em')->nullable();
            $table->timestamps();
            $table->index(['empresa_id', 'lead_id']);
        });

        Schema::table('outreach_drafts', function (Blueprint $table) {
            $table->string('primeiro_contato_chave', 60)->nullable()->unique();
        });

        // Leads already approached keep the number that reached them.
        $sent = DB::table('outreach_drafts')->where('etapa', 0)->where('status', 'sent')
            ->whereNotNull('whatsapp_channel_id')->orderBy('id')->get(['lead_id', 'whatsapp_channel_id', 'empresa_id', 'sent_at']);
        foreach ($sent as $draft) {
            DB::table('leads')->where('id', $draft->lead_id)->update([
                'canal_responsavel_id' => $draft->whatsapp_channel_id,
                'atribuido_em' => $draft->sent_at ?? now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('outreach_drafts', function (Blueprint $table) {
            $table->dropUnique(['primeiro_contato_chave']);
            $table->dropColumn('primeiro_contato_chave');
        });
        Schema::dropIfExists('lead_assignments');
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('canal_responsavel_id');
            $table->dropColumn('atribuido_em');
        });
    }
};
