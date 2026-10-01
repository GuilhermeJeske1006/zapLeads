<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The number comes from WhatsApp once linked, and the same phone may be linked again in a new
     * channel while the old one (a legacy Twilio row, an unlinked account) still exists. Inbound
     * messages are routed by wuapi account, not by number.
     */
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropUnique(['empresa_id', 'numero']);
        });
    }

    /** Fails if two channels of an empresa share a number by then. */
    public function down(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->unique(['empresa_id', 'numero']);
        });
    }
};
