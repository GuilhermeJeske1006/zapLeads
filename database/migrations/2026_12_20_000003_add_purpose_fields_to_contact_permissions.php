<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A permission now says what it allows (purpose: prospecting, marketing, support, operational),
 * on which legal basis, and, for a form, the exact text the contact accepted and its version.
 * `source` keeps where it came from (landing, ctwa, conversa_iniciada, formulario_externo,
 * importacao_com_evidencia, plus the manual ones already recorded).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_permissions', function (Blueprint $table) {
            $table->string('base_legal', 30)->nullable()->after('purpose');
            $table->text('texto_aceito')->nullable()->after('evidence');
            $table->string('versao_texto', 30)->nullable()->after('texto_aceito');
            $table->foreignId('lead_contact_id')->nullable()->after('telefone_e164')->constrained('lead_contacts')->nullOnDelete();
        });

        // Every permission recorded so far was an explicit consent to be approached.
        DB::table('contact_permissions')->whereNull('base_legal')->update(['base_legal' => 'consentimento']);
    }

    public function down(): void
    {
        Schema::table('contact_permissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lead_contact_id');
            $table->dropColumn(['base_legal', 'texto_aceito', 'versao_texto']);
        });
    }
};
