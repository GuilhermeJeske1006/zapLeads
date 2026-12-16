<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->foreignId('source_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->unique(['workflow_id', 'source_message_id']);
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table) {
            $table->dropUnique(['workflow_id', 'source_message_id']);
            $table->dropConstrainedForeignId('source_message_id');
        });
    }
};
