<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            // wuapi links the number as a device (QR code); Twilio rows are legacy and no longer send.
            $table->string('provider', 20)->default('wuapi')->after('empresa_id');
            $table->string('wuapi_account_id', 64)->nullable()->unique()->after('provider');
            // The wuapi account as last seen: initializing|qr_ready|authenticating|ready|disconnected|failed.
            $table->string('status', 20)->nullable();
            $table->string('disconnect_reason', 40)->nullable();
            $table->timestamp('last_connected_at')->nullable();
            // updatedAt of the account in the last event applied: older events arriving late are ignored.
            $table->timestamp('wuapi_updated_at')->nullable();
        });

        DB::table('whatsapp_channels')->update(['provider' => 'twilio']);

        // Known only once the QR code is scanned.
        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->string('numero')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('whatsapp_channels')->whereNull('numero')->pluck('id')->each(
            fn (int $id) => DB::table('whatsapp_channels')->where('id', $id)->update(['numero' => "pending:{$id}"])
        );

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->string('numero')->nullable(false)->change();
        });

        Schema::table('whatsapp_channels', function (Blueprint $table) {
            $table->dropUnique(['wuapi_account_id']);
            $table->dropColumn(['provider', 'wuapi_account_id', 'status', 'disconnect_reason', 'last_connected_at', 'wuapi_updated_at']);
        });
    }
};
