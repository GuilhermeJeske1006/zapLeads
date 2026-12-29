<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            // Null: the default prospecting behaviour. Only set by prospeccao:playbook.
            $table->json('playbook_prospeccao')->nullable();
        });
        Schema::table('conversations', function (Blueprint $table) {
            // What the playbook learned (pain, module, objection, demo preference, invite variant).
            $table->json('qualificacao')->nullable();
        });
        Schema::table('handoff_cases', function (Blueprint $table) {
            $table->string('destino', 10)->nullable();
            $table->json('detalhes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', fn (Blueprint $table) => $table->dropColumn('playbook_prospeccao'));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('qualificacao'));
        Schema::table('handoff_cases', fn (Blueprint $table) => $table->dropColumn(['destino', 'detalhes']));
    }
};
