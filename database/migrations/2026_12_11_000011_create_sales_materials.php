<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('titulo', 80);
            $table->string('descricao', 300);
            $table->string('path');
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::table('messages', function (Blueprint $table) {
            // No foreign key: the history keeps that an image went out after the material is removed.
            $table->unsignedBigInteger('sales_material_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('sales_material_id');
        });
        Schema::dropIfExists('sales_materials');
    }
};
