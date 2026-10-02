<?php

namespace App\Jobs;

use App\Services\Receita\ReceitaDownloader;
use App\Services\Receita\ReceitaImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * The monthly CNPJ load (newest month published, RECEITA_UFS). Hours long, so it always goes to the
 * "receita" connection, whose retry_after stays above the timeout:
 *   php artisan queue:work receita --queue=receita --timeout=14400
 */
class ImportReceitaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 4 * 3600;
    public bool $failOnTimeout = true;

    public function __construct()
    {
        $this->onConnection('receita')->onQueue('receita');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('receita-import'))->dontRelease()->expireAfter(5 * 3600)];
    }

    public function handle(ReceitaImporter $importer, ReceitaDownloader $downloader): void
    {
        $ufs = ReceitaImporter::ufs(config('services.receita.ufs'));
        $mes = $downloader->latestMonth();

        if ($importer->isCurrent($mes, $ufs)) {
            Log::info('Receita import skipped: already current', ['mes' => $mes, 'ufs' => $ufs]);
            return;
        }

        $resumo = $importer->import($mes, $ufs);

        Log::info('Receita import done', ['mes' => $mes, 'ufs' => $ufs, 'segundos' => $resumo['segundos'], 'arquivos' => $resumo['arquivos']]);
    }
}
