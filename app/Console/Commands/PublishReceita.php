<?php

namespace App\Console\Commands;

use App\Services\Receita\ReceitaImporter;
use App\Services\Receita\ReceitaPublisher;
use Illuminate\Console\Command;

class PublishReceita extends Command
{
    protected $signature = 'receita:publicar
        {--forcar : publish even if the destination already holds this month and states}';

    protected $description = 'Copy the local Receita data to the deployed app\'s Postgres (RECEITA_PUBLISH_URL)';

    public function handle(ReceitaImporter $importer, ReceitaPublisher $publisher): int
    {
        set_time_limit(0);

        if (!config('services.receita.publish_url')) {
            $this->error('RECEITA_PUBLISH_URL is not set: the Postgres of the deployed app.');

            return self::FAILURE;
        }

        $carga = $importer->current();
        if ($carga === null) {
            $this->error('The local Receita copy is empty: run php artisan receita:import first.');

            return self::FAILURE;
        }

        try {
            $publisher->prepare();

            $la = $publisher->published();
            if (!$this->option('forcar') && $la !== null && $la->mes === $carga->mes && $la->ufs === $carga->ufs) {
                $this->info("The destination already holds {$carga->mes} ({$carga->ufs}). Use --forcar to send it again.");

                return self::SUCCESS;
            }

            $host = config('database.connections.receita_destino.host') ?: parse_url((string) config('services.receita.publish_url'), PHP_URL_HOST);
            $this->info("Publishing {$carga->mes} ({$carga->ufs}) to {$host}...");

            $linhas = $publisher->publish($carga, fn (string $etapa) => $this->line('  ' . match ($etapa) {
                'indices' => 'Building indexes...',
                'troca'   => 'Swapping schemas...',
                default   => "Copying {$etapa}...",
            }));
        } catch (\Throwable $e) {
            $this->error("Publish failed, the destination kept its data: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->table(['Table', 'Rows'], collect($linhas)->map(fn (int $n, string $tabela) => [$tabela, number_format($n, 0, ',', '.')])->values()->all());
        $this->info('Done.');

        return self::SUCCESS;
    }
}
