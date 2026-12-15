<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Cloud API contact with a WhatsApp username is identified by a business-scoped user id
 * ("bsuid:BR.…", over 130 characters) instead of a phone. Kept on the conversation as well, so
 * it is found again (history, opt-out) when Meta stops sending the number.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['conversations', 'message_logs'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('telefone', 150)->change();
            });
        }

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('provider_user_id', 150)->nullable();
            $table->index(['empresa_id', 'provider_user_id']);
        });
    }

    public function down(): void
    {
        // Narrowing would cut ids already stored.
    }
};
