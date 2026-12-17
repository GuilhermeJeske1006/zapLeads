<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each number has a job: "oficial" (front desk, after-sales, people) never prospects; "comercial"
 * numbers run the prospecting agents. Every existing number stays "comercial": the user marks the
 * official one on the channels screen, the migration doesn't guess.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->string('funcao', 20)->default('comercial');
            $table->timestamp('ultimo_webhook_em')->nullable();
            $table->index(['empresa_id', 'funcao']);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'funcao']);
            $table->dropColumn(['funcao', 'ultimo_webhook_em']);
        });
    }
};
