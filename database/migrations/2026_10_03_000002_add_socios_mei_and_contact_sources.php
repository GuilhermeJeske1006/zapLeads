<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->boolean('is_mei')->nullable();
            $table->string('natureza_juridica', 4)->nullable();   // registry code, e.g. 2062 (Ltda), 2135 (empresário individual)
            $table->timestamp('descartado_em')->nullable();        // when status became "descartado" (personal data retention)
        });

        // Partners from the registry: name, role, age range. Never the (masked) CPF.
        Schema::create('lead_socios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('empresa_id')->index()->constrained()->cascadeOnDelete();
            $table->string('nome');
            $table->string('tipo', 12)->nullable();                // pf | pj | estrangeiro
            $table->unsignedSmallInteger('qualificacao_codigo')->nullable();
            $table->string('qualificacao')->nullable();
            $table->unsignedTinyInteger('faixa_etaria')->nullable(); // registry code: 1 = 0-12 ... 9 = over 80
            $table->date('data_entrada')->nullable();
            $table->string('origem', 30);                          // kept for LGPD
            $table->timestamps();

            $table->index('lead_id');
        });

        Schema::table('lead_contacts', function (Blueprint $table) {
            $table->json('origens')->nullable();                   // every source that found the number
            $table->boolean('tem_whatsapp')->nullable();           // checked on WhatsApp; null = not checked
            $table->string('business_name')->nullable();           // WhatsApp Business profile name, when there is one
        });

        DB::table('leads')->where('porte', 'MEI')->update(['is_mei' => true]);
        DB::table('leads')->whereNotNull('porte')->where('porte', '!=', 'MEI')->update(['is_mei' => false]);
        DB::table('leads')->where('status', 'descartado')->update(['descartado_em' => DB::raw('updated_at')]);
        DB::table('lead_contacts')->select('id', 'origem')->orderBy('id')->chunkById(500, function ($contacts) {
            foreach ($contacts as $contact) {
                DB::table('lead_contacts')->where('id', $contact->id)->update(['origens' => json_encode([$contact->origem])]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('lead_contacts', function (Blueprint $table) {
            $table->dropColumn(['origens', 'tem_whatsapp', 'business_name']);
        });

        Schema::dropIfExists('lead_socios');

        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['is_mei', 'natureza_juridica', 'descartado_em']);
        });
    }
};
