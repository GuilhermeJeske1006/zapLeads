<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            // The day or period the contact accepted, in their words: someone still confirms the time.
            $table->string('reuniao_quando', 160)->nullable();
            $table->timestamp('reuniao_combinada_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['reuniao_quando', 'reuniao_combinada_em']);
        });
    }
};
