<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // wuapi codes are words, not Twilio's 5 digits: "proxy_spend_cap_reached".
        Schema::table('messages', function (Blueprint $table) {
            $table->string('error_code', 40)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('error_code', 10)->nullable()->change();
        });
    }
};
