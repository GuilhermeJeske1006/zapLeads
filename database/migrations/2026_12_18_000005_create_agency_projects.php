<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas')->cascadeOnDelete();
            $table->string('status', 16)->default('draft');
            $table->string('template_slug')->nullable();
            $table->boolean('domain_required')->default(false);
            $table->foreignId('tested_version_id')->nullable()->constrained('agent_versions')->nullOnDelete();
            $table->string('tested_configuration', 64)->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->foreignId('pilot_channel_id')->nullable()->constrained('whatsapp_channels')->nullOnDelete();
            $table->string('pilot_contact_hash', 64)->nullable();
            $table->timestamp('pilot_started_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_projects');
    }
};
