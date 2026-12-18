<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B2B prospecting on legitimate interest: who confirmed the assessment, when and which version
 * (null = off), and the legal basis each prospecting message went out on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->timestamp('legitimo_interesse_em')->nullable();
            $table->foreignId('legitimo_interesse_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('legitimo_interesse_versao', 30)->nullable();
        });

        Schema::table('outreach_attempts', function (Blueprint $table) {
            $table->string('base_legal', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outreach_attempts', function (Blueprint $table) {
            $table->dropColumn('base_legal');
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('legitimo_interesse_por');
            $table->dropColumn(['legitimo_interesse_em', 'legitimo_interesse_versao']);
        });
    }
};
