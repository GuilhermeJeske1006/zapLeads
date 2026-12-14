<?php

namespace App\Console\Commands;

use App\Services\Knowledge\KnowledgeService;
use Illuminate\Console\Command;

/**
 * Enforces per-tenant knowledge base document retention policies by purging expired chunks and
 * marking expired documents as deleted.
 */
class PurgeExpiredKnowledge extends Command
{
    protected $signature = 'knowledge:purge-expired';

    protected $description = 'Remove chunks e marca como excluídos os documentos de conhecimento vencidos (retenção).';

    public function handle(KnowledgeService $knowledge): int
    {
        $purged = $knowledge->purgeExpired();
        $this->info("Documentos expirados expurgados: {$purged}");

        return self::SUCCESS;
    }
}
