<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The number a message went through. One conversation can span the empresa's numbers (the
     * contact met Caio on the commercial one, then wrote to Lia on the official one), and the bot
     * must know which assistant said what. Null: older than this column.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->unsignedBigInteger('whatsapp_channel_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['whatsapp_channel_id']);
            $table->dropColumn('whatsapp_channel_id');
        });
    }
};
