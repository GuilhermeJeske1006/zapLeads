<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['link_teste', 'link_contratacao'] as $column) {
            if (!Schema::hasColumn('empresas', $column)) {
                Schema::table('empresas', fn (Blueprint $table) => $table->string($column, 200)->nullable());
            }
        }
    }

    public function down(): void
    {
        Schema::table('empresas', fn (Blueprint $table) => $table->dropColumn(['link_teste', 'link_contratacao']));
    }
};
