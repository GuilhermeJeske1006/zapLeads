<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The first migrations created these columns with enum(), which is a CHECK constraint. On SQLite
 * later ->change() calls rebuilt the tables and dropped those checks, and the code has since written
 * values outside the original lists (prospecting_searches "queued", conversations "open", messages
 * "received", ...). Postgres kept them, so the same writes failed there. The lists are not the
 * source of truth any more: drop them so every database accepts what the models write.
 */
return new class extends Migration
{
    private const CHECKS = [
        'campaigns' => ['campaigns_status_check'],
        'conversations' => ['conversations_status_check'],
        'message_logs' => ['message_logs_direcao_check', 'message_logs_status_check', 'message_logs_tipo_check'],
        'messages' => ['messages_sender_check', 'messages_status_check', 'messages_type_check'],
        'prospecting_searches' => ['prospecting_searches_status_check'],
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::CHECKS as $table => $constraints) {
            foreach ($constraints as $constraint) {
                DB::statement(sprintf('ALTER TABLE "%s" DROP CONSTRAINT IF EXISTS "%s"', $table, $constraint));
            }
        }
    }

    public function down(): void
    {
        // The old lists reject rows the app writes today: not restored.
    }
};
