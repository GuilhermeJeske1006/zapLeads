<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops what the removed modules left behind (agenda, catalog, campaigns, brands and domains,
 * workflows, tools, integrations, billing, post-sale, agency projects). No code reads any of it.
 */
return new class extends Migration
{
    /** In dependency order: a table comes before the ones it points to. */
    private const TABLES = [
        'agency_projects', 'agent_delegations', 'agent_tools', 'approval_requests', 'brand_users',
        'calendar_connections', 'campaign_leads', 'customer_milestones', 'domains', 'meeting_reminders',
        'produtos', 'solution_templates', 'subscription_items', 'subscriptions',
        'whatsapp_sender_registrations', 'workflow_runs', 'brands', 'campaigns', 'integration_events',
        'meetings', 'tool_runs', 'tools', 'veddi_clientes', 'workflow_versions', 'integrations',
        'sellers', 'workflows',
    ];

    public function up(): void
    {
        // SQLite rebuilds a table to drop a foreign key: with the keys on, that would cascade.
        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('conversations', fn (Blueprint $table) => $table->dropConstrainedForeignId('campaign_id'));
            Schema::table('messages', fn (Blueprint $table) => $table->dropConstrainedForeignId('meeting_id'));
            Schema::table('empresas', fn (Blueprint $table) => $table->dropConstrainedForeignId('brand_id'));

            Schema::table('empresas', function (Blueprint $table) {
                $table->dropUnique(['agenda_token']);
                $table->dropUnique(['veddi_webhook_token']);
                $table->dropColumn([
                    'agenda_ativa', 'agenda_dias', 'agenda_inicio', 'agenda_fim', 'agenda_duracao',
                    'agenda_antecedencia_horas', 'agenda_horizonte_dias', 'agenda_token',
                    'modulos_habilitados', 'reuniao_auto_encerrar_horas',
                    'veddi_webhook_token', 'veddi_webhook_secret', 'pos_venda_ativo',
                ]);
            });
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['stripe_id']);
                $table->dropColumn(['stripe_id', 'pm_type', 'pm_last_four', 'trial_ends_at']);
            });
            Schema::table('agent_runs', function (Blueprint $table) {
                $table->dropIndex(['parent_run_id']);
                $table->dropColumn('parent_run_id');
            });
            Schema::table('whatsapp_templates', fn (Blueprint $table) => $table->dropColumn('synced_at'));
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->dropIndex(['brand_id', 'created_at']);
                $table->dropColumn('brand_id');
            });

            foreach (self::TABLES as $table) {
                Schema::dropIfExists($table);
            }
        });
    }

    public function down(): void
    {
        // The dropped data only comes back from a backup.
    }
};
