<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-user tenant membership (docs/PLANO_EVOLUCAO_BOT.md, phase 1). Additive only: empresas.user_id
 * stays intact so every existing 1:1 query continues working while membership/RBAC is introduced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empresa_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 30)->default('owner'); // owner | admin | operator
            $table->timestamps();

            $table->unique(['empresa_id', 'user_id']);
            $table->index(['user_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empresa_users');
    }
};
