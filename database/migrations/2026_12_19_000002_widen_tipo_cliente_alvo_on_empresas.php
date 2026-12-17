<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The target customer text is written by the studio draft (up to 500 chars)
 * and by the prospecting wizard (a join of every chosen type). SQLite never
 * enforced the 255 limit; Postgres rejects the write.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->text('tipo_cliente_alvo')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('tipo_cliente_alvo')->nullable()->change();
        });
    }
};
