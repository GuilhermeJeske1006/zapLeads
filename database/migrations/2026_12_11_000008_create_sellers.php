<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sellers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('nome', 80);
            $table->string('email', 190)->nullable();
            // Encrypted: whoever has the address reads the whole calendar.
            $table->text('calendar_url')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamp('calendar_synced_at')->nullable();
            $table->string('calendar_error', 20)->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'ativo']);
        });

        Schema::table('meetings', function (Blueprint $table) {
            $table->foreignId('seller_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('seller_id');
        });
        Schema::dropIfExists('sellers');
    }
};
