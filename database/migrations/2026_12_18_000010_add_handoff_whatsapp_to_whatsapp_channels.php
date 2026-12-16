<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->string('handoff_whatsapp', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropColumn('handoff_whatsapp');
        });
    }
};
