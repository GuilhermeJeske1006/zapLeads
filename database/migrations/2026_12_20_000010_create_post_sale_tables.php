<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Post-sale journey fed by Veddi events (spec §8):
 * - integration_events: signed webhook inbox, one row per external event id, processed on the queue;
 * - veddi_clientes: the restaurant that is a Veddi customer (its own company and branches), not the lead;
 * - customer_milestones: confirmed facts (trial, activation, first real order...), one per kind.
 * Post-sale messages stay off (empresas.pos_venda_ativo) until someone turns them on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('provedor', 20);
            $table->string('event_id', 120);
            $table->string('evento', 60);
            $table->string('schema_version', 20)->nullable();
            $table->string('external_company_id', 80)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->text('payload');
            $table->string('status', 12)->default('recebido');
            $table->string('erro', 120)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'provedor', 'event_id']);
            $table->index(['empresa_id', 'status']);
        });

        Schema::create('veddi_clientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('external_company_id', 80);
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->string('nome', 255)->nullable();
            $table->string('contato_nome', 120)->nullable();
            $table->string('telefone_e164', 32)->nullable();
            $table->json('filiais')->nullable();
            $table->json('modulos')->nullable();
            $table->string('etapa', 20)->default('desconhecido');
            $table->timestamp('ultimo_evento_em')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'external_company_id']);
            $table->index(['empresa_id', 'telefone_e164']);
        });

        Schema::create('customer_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('veddi_cliente_id')->constrained('veddi_clientes')->cascadeOnDelete();
            $table->string('marco', 60);
            $table->string('referencia', 80)->nullable();
            $table->timestamp('occurred_at');
            $table->foreignId('integration_event_id')->nullable()->constrained('integration_events')->nullOnDelete();
            $table->timestamps();

            $table->unique(['veddi_cliente_id', 'marco']);
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->string('veddi_webhook_token', 40)->nullable()->unique();
            $table->text('veddi_webhook_secret')->nullable();
            $table->boolean('pos_venda_ativo')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropUnique(['veddi_webhook_token']);
            $table->dropColumn(['veddi_webhook_token', 'veddi_webhook_secret', 'pos_venda_ativo']);
        });
        Schema::dropIfExists('customer_milestones');
        Schema::dropIfExists('veddi_clientes');
        Schema::dropIfExists('integration_events');
    }
};
