<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The assistant's name on each commercial number (Lia, Caio) and the domains a bot reply may link
 * to (agenda, support, documentation). The first message stays without links.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->string('assistente_nome', 40)->nullable();
        });
        Schema::table('empresas', function (Blueprint $table) {
            $table->json('links_permitidos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('links_permitidos');
        });
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropColumn('assistente_nome');
        });
    }
};
