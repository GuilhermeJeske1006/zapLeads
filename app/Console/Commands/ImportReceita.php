<?php

namespace App\Console\Commands;

use App\Services\Receita\ReceitaDownloader;
use App\Services\Receita\ReceitaDownloadException;
use App\Services\Receita\ReceitaImporter;
use App\Services\Receita\ReceitaSchema;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Loads a month of the CNPJ open data into the "receita" connection (see ReceitaImporter).
 * Runs monthly on the "receita" queue (ImportReceitaJob); this is the manual way in.
 */
class ImportReceita extends Command
{
    protected $signature = 'receita:import
        {--uf=* : states to import (default: RECEITA_UFS)}
        {--mes= : month, YYYY-MM (default: the newest published)}
        {--url= : base URL instead of the official share: with {mes}, or one month\'s folder on a mirror}
        {--sem-download : use only the zips already on disk (they are kept)}
        {--forcar : import again even if "atual" already holds this month and states}';

    protected $description = 'Import the Federal Revenue CNPJ open data (active establishments of the chosen states)';

    private float $lastLine = 0;

    public function handle(): int
    {
        $download = !$this->option('sem-download');
        $url = $this->option('url') ?: null;
        $downloader = new ReceitaDownloader($url);
        $importer = app(ReceitaImporter::class, ['downloader' => $downloader]);

        try {
            $ufs = ReceitaImporter::ufs($this->option('uf') ?: config('services.receita.ufs'));
            $mes = $this->month($downloader, $download, $url);
            ReceitaSchema::forMonth($mes);
        } catch (InvalidArgumentException|ReceitaDownloadException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        if (!$this->option('forcar') && $importer->isCurrent($mes, $ufs)) {
            $this->info("\"atual\" already holds {$mes} for " . implode(', ', $ufs) . '. Use --forcar to import again.');
            return self::SUCCESS;
        }

        $this->info("Importing {$mes} for " . implode(', ', $ufs) . ($download ? '' : ' (zips on disk only)') . '...');

        try {
            $resumo = $importer->import($mes, $ufs, $download, fn (string $etapa, array $info) => $this->progress($etapa, $info));
        } catch (\Throwable $e) {
            $this->newLine();
            $this->error("Import failed, \"atual\" was kept: {$e->getMessage()}");
            return self::FAILURE;
        }

        $this->newLine();
        $this->table(['File', 'Read', 'Kept'], collect($resumo['arquivos'])->map(fn (array $n, string $file) => [
            $file, number_format($n['lidas'], 0, ',', '.'), number_format($n['aceitas'], 0, ',', '.'),
        ])->values()->all());
        $this->info(sprintf('Done in %s. "atual" now holds %s.', gmdate('H\h i\m s\s', $resumo['segundos']), $mes));

        return self::SUCCESS;
    }

    private function month(ReceitaDownloader $downloader, bool $download, ?string $url): string
    {
        if ($mes = $this->option('mes')) {
            return $mes;
        }

        if (!$download || ($url !== null && !str_contains($url, '{mes}'))) {
            throw new InvalidArgumentException('Pass --mes=YYYY-MM with --sem-download or a --url without {mes}.');
        }

        return $downloader->latestMonth();
    }

    private function progress(string $etapa, array $info): void
    {
        $line = match ($etapa) {
            'download' => sprintf('  %s: downloading %s of %s MB', $info['arquivo'], intdiv($info['bytes'], 1048576), intdiv($info['total'], 1048576)),
            'leitura'  => sprintf('  %s: %s read, %s kept', $info['arquivo'], number_format($info['lidas'], 0, ',', '.'), number_format($info['aceitas'], 0, ',', '.')),
            'indices'  => '  Building indexes...',
            'troca'    => '  Swapping schemas...',
            default    => null,
        };

        // Download chunks come every MB: at most a few redraws a second.
        $final = $etapa !== 'download' && ($info['fim'] ?? true);
        if ($line === null || (!$final && microtime(true) - $this->lastLine < 0.5)) {
            return;
        }
        $this->lastLine = microtime(true);

        if ($this->output->isDecorated()) {
            $this->output->write("\r\033[K{$line}" . ($final ? "\n" : ''));
        } elseif ($final) {
            $this->line($line);
        }
    }
}
