<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->boolean('piloto_ativo')->default(false);
            $table->unsignedSmallInteger('piloto_abordagens_dia')->default(10);
            $table->unsignedSmallInteger('piloto_buscas_dia')->default(2);
            $table->decimal('piloto_gasto_dia_usd', 8, 2)->default(2);
            $table->timestamp('piloto_ultima_execucao_at')->nullable();

            $table->boolean('agenda_ativa')->default(false);
            $table->json('agenda_dias')->nullable();
            $table->string('agenda_inicio', 5)->default('09:00');
            $table->string('agenda_fim', 5)->default('18:00');
            $table->unsignedSmallInteger('agenda_duracao')->default(30);
            $table->unsignedSmallInteger('agenda_antecedencia_horas')->default(3);
            $table->unsignedSmallInteger('agenda_horizonte_dias')->default(14);
            $table->string('agenda_token', 64)->nullable()->unique();
        });

        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            // Same as starts_at while scheduled, null afterwards: two bookings of one time can't both be saved.
            $table->string('slot_key', 32)->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->string('origem', 10)->default('bot');
            // Called off in the panel: the bot must not book that time for the lead again.
            $table->boolean('cancelled_by_owner')->default(false);
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'slot_key']);
            $table->index(['status', 'starts_at']);
        });

        Schema::create('autopilot_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('tipo', 40);
            $table->json('dados')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['empresa_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('autopilot_events');
        Schema::dropIfExists('meetings');
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropUnique(['agenda_token']);
            $table->dropColumn([
                'piloto_ativo', 'piloto_abordagens_dia', 'piloto_buscas_dia', 'piloto_gasto_dia_usd', 'piloto_ultima_execucao_at',
                'agenda_ativa', 'agenda_dias', 'agenda_inicio', 'agenda_fim', 'agenda_duracao',
                'agenda_antecedencia_horas', 'agenda_horizonte_dias', 'agenda_token',
            ]);
        });
    }
};
