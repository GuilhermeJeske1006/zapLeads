<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The lead's code in the link the front desk forwards to the owner (OwnerBridge): the owner's
 * first message carries it, so their conversation joins the lead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('ponte_codigo', 12)->nullable();
            $table->unique(['empresa_id', 'ponte_codigo']);
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropUnique(['empresa_id', 'ponte_codigo']);
            $table->dropColumn('ponte_codigo');
        });
    }
};
