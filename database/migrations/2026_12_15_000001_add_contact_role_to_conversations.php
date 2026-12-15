<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            // Who is answering (ContactRoleReader): dono, funcionario, empresa, desconhecido, sem_nome.
            $table->string('papel_contato', 20)->nullable();
            // What the contact said about themselves in their own words: dono or funcionario.
            $table->string('papel_declarado', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['papel_contato', 'papel_declarado']);
        });
    }
};
