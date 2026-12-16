<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->unsignedSmallInteger('bot_espera_min_seg')->nullable()->after('bot_horario_fim');
            $table->unsignedSmallInteger('bot_espera_max_seg')->nullable()->after('bot_espera_min_seg');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['bot_espera_min_seg', 'bot_espera_max_seg']);
        });
    }
};
