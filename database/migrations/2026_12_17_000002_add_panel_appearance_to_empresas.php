<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('painel_cor_primaria', 7)->nullable();
            $table->string('painel_cor_fundo', 7)->nullable();
            $table->string('painel_fonte', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['painel_cor_primaria', 'painel_cor_fundo', 'painel_fonte']);
        });
    }
};
