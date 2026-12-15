<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            // What the conversations with the company taught (LeadMemory): kept across numbers and weeks.
            $table->json('memoria')->nullable();
            $table->timestamp('memoria_atualizada_em')->nullable();
        });

        Schema::table('empresas', function (Blueprint $table) {
            // The first message to a number the lead's own team passed on goes out without review.
            $table->boolean('indicacao_envio_automatico')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['memoria', 'memoria_atualizada_em']);
        });
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('indicacao_envio_automatico');
        });
    }
};
