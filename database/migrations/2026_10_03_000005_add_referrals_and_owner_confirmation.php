<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The first message to a contact the lead's team passed on (ReferralService).
        Schema::table('outreach_drafts', function (Blueprint $table) {
            $table->boolean('indicacao')->default(false);
        });

        // The WhatsApp profile name of the number matched the decision maker or a partner.
        Schema::table('lead_contacts', function (Blueprint $table) {
            $table->timestamp('dono_confirmado_em')->nullable();
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('dono_confirmado_em')->nullable();
        });

        // Which sources led to the owner's number (dono) and which to the company's (empresa), to
        // tune config/enrichment.php. No personal data: it outlives the contact.
        Schema::create('lead_contact_outcomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('origem', 30);
            $table->string('resultado', 10);                       // dono | empresa
            $table->unsignedTinyInteger('confianca')->nullable(); // the number's score at the time
            $table->timestamps();

            $table->unique(['lead_contact_id', 'origem']);
            $table->index(['origem', 'resultado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_contact_outcomes');

        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('dono_confirmado_em');
        });

        Schema::table('lead_contacts', function (Blueprint $table) {
            $table->dropColumn('dono_confirmado_em');
        });

        Schema::table('outreach_drafts', function (Blueprint $table) {
            $table->dropColumn('indicacao');
        });
    }
};
