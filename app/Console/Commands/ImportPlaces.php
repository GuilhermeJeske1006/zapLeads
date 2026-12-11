<?php

namespace App\Console\Commands;

use App\Services\Places\OvertureImporter;
use App\Services\Places\PlacesDatabase;
use Illuminate\Console\Command;

class ImportPlaces extends Command
{
    protected $signature = 'places:import
        {--arquivo= : load an export already on disk (one JSON per line) instead of running DuckDB}
        {--release= : Overture release (default: PLACES_RELEASE, else the latest)}
        {--force : import even when this release and area are already loaded}
        {--publicar : send the copy already here to PLACES_DISK, without importing}';

    protected $description = 'Load Overture Maps Places (open data) into the local places database used by prospecting';

    public function handle(OvertureImporter $importer, PlacesDatabase $database): int
    {
        // A country-sized export holds millions of lines.
        set_time_limit(0);

        try {
            if ($this->option('publicar')) {
                $this->publish($database);
                return self::SUCCESS;
            }

            if ($this->option('release')) {
                config(['places.release' => $this->option('release')]);
            }
            $release = $importer->release();

            if (!$this->option('force') && !$this->option('arquivo') && $importer->isCurrent($release)) {
                $this->info("Release {$release} already imported (use --force to load it again).");
                return self::SUCCESS;
            }

            $this->info("Importing Overture Places {$release}...");
            $inicio = microtime(true);
            $total = $importer->import($release, $this->option('arquivo') ?: null);

            $this->info(sprintf('%d places in %s (%d s).', $total, $database->path(), microtime(true) - $inicio));

            if (config('places.disk')) {
                $this->publish($database);
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function publish(PlacesDatabase $database): void
    {
        $database->publish();
        $this->info('Copy published to the disk "' . config('places.disk') . '".');
    }
}
