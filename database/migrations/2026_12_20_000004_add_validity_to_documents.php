<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A knowledge document says when it was last reviewed, until when it holds and who answers for
 * it. Past valido_ate it leaves the agent's search; prices come only from a valid "preco" one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('tipo', 20)->default('geral')->after('titulo');
            $table->timestamp('revisado_em')->nullable()->after('indexed_at');
            $table->timestamp('valido_ate')->nullable()->after('revisado_em');
            $table->string('responsavel', 100)->nullable()->after('valido_ate');
            $table->index(['empresa_id', 'tipo', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'tipo', 'status']);
            $table->dropColumn(['tipo', 'revisado_em', 'valido_ate', 'responsavel']);
        });
    }
};
