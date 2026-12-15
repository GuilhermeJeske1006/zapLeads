<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->unsignedSmallInteger('piloto_retorno_bot_horas')->default(0);
            $table->unsignedSmallInteger('reuniao_auto_encerrar_horas')->default(0);
            $table->boolean('notificar_dono_whatsapp')->default(false);
            $table->string('notificar_dono_telefone', 32)->nullable();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('human_taken_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('human_taken_at');
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn([
                'piloto_retorno_bot_horas',
                'reuniao_auto_encerrar_horas',
                'notificar_dono_whatsapp',
                'notificar_dono_telefone',
            ]);
        });
    }
};
