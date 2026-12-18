<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a message to the contact was written by a person: "painel" (the chat) or "celular"
     * (the linked phone itself, WhatsApp app or Web). Null: automatic, or older than this column.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('origem', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('origem');
        });
    }
};
