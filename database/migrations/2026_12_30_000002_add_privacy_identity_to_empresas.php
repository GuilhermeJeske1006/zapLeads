<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who answers for the data, shown on the public privacy page. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('razao_social')->nullable();
            $table->string('cnpj', 20)->nullable();
            $table->string('email_privacidade')->nullable();
            // The company's own, fuller policy, linked from ours.
            $table->string('url_privacidade')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['razao_social', 'cnpj', 'email_privacidade', 'url_privacidade']);
        });
    }
};
