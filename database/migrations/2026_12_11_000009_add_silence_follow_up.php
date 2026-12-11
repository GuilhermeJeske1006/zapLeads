<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            // Minutes of silence after a question of the bot; 0 turns the step off.
            $table->unsignedSmallInteger('silencio_cutucar_min')->default(15);
            $table->unsignedSmallInteger('silencio_avisar_min')->default(60);
        });

        Schema::table('conversations', function (Blueprint $table) {
            // The bot's message still waiting for an answer.
            $table->unsignedBigInteger('silencio_message_id')->nullable()->index();
            $table->timestamp('silencio_desde')->nullable();
            $table->timestamp('silencio_cutucado_em')->nullable();
            $table->timestamp('silencio_avisado_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['silencio_message_id']);
            $table->dropColumn(['silencio_message_id', 'silencio_desde', 'silencio_cutucado_em', 'silencio_avisado_em']);
        });
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['silencio_cutucar_min', 'silencio_avisar_min']);
        });
    }
};
