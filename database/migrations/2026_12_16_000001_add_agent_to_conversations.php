<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The bot that holds a conversation: it keeps answering it until it can't (inactive, unpublished). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            // No foreign key: deleting an agent must not touch the conversation, which is re-routed on the next message.
            $table->unsignedBigInteger('agent_id')->nullable()->after('whatsapp_channel_id');
            $table->index(['empresa_id', 'agent_id']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'agent_id']);
            $table->dropColumn('agent_id');
        });
    }
};
