<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an agent may do with a tool: run it (auto), ask a person first (aprovacao) or never
 * (proibida). Money, contracts, fiscal and admin tools are proibida whatever was chosen
 * (Tool::forbiddenByNature); existing rows are classified by the model's saving hook on
 * their next save, and ToolExecutor checks the nature on every call anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->string('politica', 12)->default('auto')->after('requires_approval');
        });
    }

    public function down(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->dropColumn('politica');
        });
    }
};
