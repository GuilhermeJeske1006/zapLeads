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
            // MySQL needs an index for the empresa_id foreign key before the unique one can go.
            $table->index('empresa_id', 'wc_empresa_idx');
            $table->dropUnique(['empresa_id', 'numero']);
        });
    }

    /** Fails if two channels of an empresa share a number by then. */
    public function down(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->unique(['empresa_id', 'numero']);
        });

        if (Schema::hasIndex('whatsapp_channels', 'wc_empresa_idx')) {
            Schema::table('whatsapp_channels', fn (Blueprint $table) => $table->dropIndex('wc_empresa_idx'));
        }
    }
};
