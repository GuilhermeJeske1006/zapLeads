<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prospecting_searches', function (Blueprint $table) {
            $table->double('radius_km')->change();
        });
    }

    public function down(): void
    {
        Schema::table('prospecting_searches', function (Blueprint $table) {
            $table->decimal('radius_km', 8, 2)->change();
        });
    }
};
