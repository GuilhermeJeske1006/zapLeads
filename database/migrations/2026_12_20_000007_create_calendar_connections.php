<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Calendar: one connection for the empresa's own agenda or per seller. Meetings carry
 * what the external event needs to be found again (uuid = requestId and private property),
 * its sync state and the outcome. Reminders get one row per meeting version and lead time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('seller_id')->nullable()->constrained('sellers')->cascadeOnDelete();
            $table->string('provedor', 20)->default('google');
            $table->string('conta_email', 190)->nullable();
            $table->string('calendar_id', 255)->default('primary');
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expira_em')->nullable();
            $table->string('status', 20)->default('ativo');
            $table->string('ultimo_erro', 60)->nullable();
            $table->timestamp('freebusy_em')->nullable();
            $table->timestamps();
            $table->index(['empresa_id', 'seller_id', 'provedor']);
        });

        Schema::table('meetings', function (Blueprint $table) {
            $table->string('uuid', 36)->nullable()->unique();
            $table->unsignedInteger('versao')->default(1);
            $table->string('externo_provedor', 20)->nullable();
            $table->string('externo_evento_id', 255)->nullable();
            $table->string('conferencia_url', 500)->nullable();
            $table->string('sync_status', 20)->nullable();
            $table->string('sync_erro', 60)->nullable();
            $table->string('resultado', 20)->default('desconhecido');
        });

        Schema::create('meeting_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meeting_id')->constrained('meetings')->cascadeOnDelete();
            $table->string('chave', 80)->unique();
            $table->string('resultado', 20)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_reminders');
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropUnique(['uuid']);
            $table->dropColumn(['uuid', 'versao', 'externo_provedor', 'externo_evento_id', 'conferencia_url', 'sync_status', 'sync_erro', 'resultado']);
        });
        Schema::dropIfExists('calendar_connections');
    }
};
