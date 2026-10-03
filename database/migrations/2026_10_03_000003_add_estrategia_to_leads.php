<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('estrategia', 20)->nullable();   // direto | pedir_indicacao; null: no WhatsApp worth messaging
        });

        // Contacts were scored on the old scale (WhatsApp evidence, 0-100): score them on the new one.
        Artisan::call('leads:rescore-contacts');
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('estrategia');
        });
    }
};
