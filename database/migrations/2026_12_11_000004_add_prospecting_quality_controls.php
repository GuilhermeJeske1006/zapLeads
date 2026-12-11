<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('telefone_e164', 25);
            $table->string('purpose', 30)->default('prospecting');
            $table->string('source', 50);
            $table->text('evidence');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['empresa_id', 'telefone_e164', 'purpose']);
        });

        Schema::create('lead_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 30);
            $table->timestamp('reached_at');
            $table->text('evidence')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['lead_id', 'stage']);
            $table->index(['empresa_id', 'stage', 'reached_at']);
        });

        Schema::create('opportunity_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 40);
            $table->string('source_key', 100);
            $table->string('status', 20)->default('open');
            $table->timestamp('due_at');
            $table->timestamp('completed_at')->nullable();
            $table->text('resolution')->nullable();
            $table->timestamps();
            $table->unique(['empresa_id', 'source_key']);
            $table->index(['empresa_id', 'status', 'due_at']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('automation_purpose', 30)->nullable();
            $table->foreignId('meeting_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('meeting_id');
            $table->dropColumn('automation_purpose');
        });
        Schema::dropIfExists('opportunity_tasks');
        Schema::dropIfExists('lead_milestones');
        Schema::dropIfExists('contact_permissions');
    }
};
