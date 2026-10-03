<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('cnpj_site', 14)->nullable();                 // printed on the lead's site; cnpj is the confirmed one
            $table->string('cnpj_match_status', 15)->nullable();         // encontrado | ambiguo | nao_encontrado
            $table->string('cnpj_match_metodo', 10)->nullable();         // telefone | site | nome | manual
            $table->unsignedTinyInteger('cnpj_match_score')->nullable();
            $table->json('cnpj_candidatos')->nullable();                 // when ambiguous, for the user to choose
        });

        // Until now the only CNPJ source was the lead's site.
        DB::table('leads')->whereNotNull('cnpj')->update(['cnpj_site' => DB::raw('cnpj')]);
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['cnpj_site', 'cnpj_match_status', 'cnpj_match_metodo', 'cnpj_match_score', 'cnpj_candidatos']);
        });
    }
};
