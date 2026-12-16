<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('automation_reply_state', 24)->nullable();
            $table->index(['automation_reply_state', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['automation_reply_state', 'updated_at']);
            $table->dropColumn('automation_reply_state');
        });
    }
};
