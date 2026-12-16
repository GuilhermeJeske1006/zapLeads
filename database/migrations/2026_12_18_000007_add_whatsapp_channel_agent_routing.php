<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('conversations', function (Blueprint $table) {
            // Zero identifies the original shared inbox. Keep scoped history even if a channel is removed.
            $table->unsignedBigInteger('channel_scope_id')->default(0);
            $table->unique(['empresa_id', 'channel_scope_id', 'telefone'], 'conversations_scoped_phone_unique');
            $table->unique(['empresa_id', 'channel_scope_id', 'telefone_e164'], 'conversations_scoped_e164_unique');
        });

        $hasLegacyPhoneIndex = Schema::hasIndex('conversations', 'conversations_empresa_id_telefone_unique', 'unique');
        Schema::table('conversations', function (Blueprint $table) use ($hasLegacyPhoneIndex) {
            if ($hasLegacyPhoneIndex) {
                $table->dropUnique('conversations_empresa_id_telefone_unique');
            }
            $table->dropUnique(['empresa_id', 'telefone_e164']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->unique(['empresa_id', 'telefone'], 'conversations_empresa_id_telefone_unique');
            $table->unique(['empresa_id', 'telefone_e164']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique('conversations_scoped_phone_unique');
            $table->dropUnique('conversations_scoped_e164_unique');
            $table->dropColumn('channel_scope_id');
        });

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_id');
        });
    }
};
