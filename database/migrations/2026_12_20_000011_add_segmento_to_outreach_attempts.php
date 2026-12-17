<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The lead's ramo (ApproachProfile) at send time: the angle A/B runs per segment once it has enough sends. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outreach_attempts', function (Blueprint $table) {
            $table->string('segmento', 60)->nullable();
            $table->index(['empresa_id', 'segmento']);
        });
    }

    public function down(): void
    {
        Schema::table('outreach_attempts', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'segmento']);
            $table->dropColumn('segmento');
        });
    }
};
