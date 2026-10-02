<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Numbers are WuzAPI instances on our own server: each has its own id, token and webhook HMAC
     * key (both encrypted). Rows from wuapi, if any, keep provider "wuapi" and no longer send.
     */
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropUnique(['wuapi_account_id']);
        });

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->renameColumn('wuapi_account_id', 'provider_account_id');
            $table->dropColumn('wuapi_updated_at');
        });

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->unique(['provider', 'provider_account_id']);
            $table->text('provider_token')->nullable()->after('provider_account_id');
            $table->text('webhook_hmac_key')->nullable()->after('provider_token');
            $table->string('provider', 20)->default('wuzapi')->change();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropUnique(['provider', 'provider_account_id']);
            $table->dropColumn(['provider_token', 'webhook_hmac_key']);
            $table->string('provider', 20)->default('wuapi')->change();
        });

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->renameColumn('provider_account_id', 'wuapi_account_id');
            $table->timestamp('wuapi_updated_at')->nullable();
        });

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->unique(['wuapi_account_id']);
        });
    }
};
