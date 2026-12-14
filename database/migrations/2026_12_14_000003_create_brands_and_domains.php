<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * White label brands and verified custom domains (docs/PLANO_EVOLUCAO_BOT.md, phase 2).
 * Additive only: existing deployments keep default branding and all modules enabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('nome', 100);
            $table->string('logo_path', 255)->nullable();
            $table->string('favicon_path', 255)->nullable();
            $table->string('cor_primaria', 7)->default('#16a34a');
            $table->string('cor_fundo', 7)->default('#030712');
            $table->string('tema', 10)->default('dark'); // dark | light
            $table->string('login_titulo', 120)->nullable();
            $table->string('login_subtitulo', 300)->nullable();
            $table->string('suporte_email', 150)->nullable();
            $table->string('suporte_url', 255)->nullable();
            $table->string('termos_url', 255)->nullable();
            $table->json('modulos')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->string('hostname', 253)->unique();
            // admin | product | tenant_subdomain | tenant_custom | partner
            $table->string('tipo', 30)->default('tenant_custom');
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained()->nullOnDelete();
            $table->json('modulos')->nullable();
            // pending | verified | provisioning | active | failed | disabled
            $table->string('status', 20)->default('pending');
            $table->string('verification_token', 64);
            $table->timestamp('dns_verified_at')->nullable();
            $table->string('tls_provider', 40)->nullable();
            $table->string('tls_external_id', 120)->nullable();
            // none | pending | provisioning | active | failed
            $table->string('tls_status', 30)->default('none');
            $table->timestamp('tls_expires_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestamps();

            $table->index(['status', 'hostname']);
            $table->index(['empresa_id', 'status']);
            $table->index(['brand_id', 'status']);
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->foreignId('brand_id')->nullable()->constrained('brands')->nullOnDelete();
            $table->json('modulos_habilitados')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('brand_id');
            $table->dropColumn('modulos_habilitados');
        });
        Schema::dropIfExists('domains');
        Schema::dropIfExists('brands');
    }
};
