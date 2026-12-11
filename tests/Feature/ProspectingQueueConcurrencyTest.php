<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class ProspectingQueueConcurrencyTest extends TestCase
{
    public function test_two_real_workers_send_once_recheck_revocation_and_record_heartbeats(): void
    {
        $database = realpath(sys_get_temp_dir()).'/zapleads-queue-probe-'.bin2hex(random_bytes(8)).'.sqlite';
        touch($database);
        $processes = [];
        $fixture = base_path('tests/Fixtures/prospecting_queue_probe.php');
        $environment = ['APP_ENV' => 'testing', 'APP_CONFIG_CACHE' => $database.'.config',
            'DB_URL' => false, 'DATABASE_URL' => false, 'DB_DATABASE' => $database];
        try {
            $setup = new Process([PHP_BINARY, $fixture, 'setup', $database], base_path(), $environment, timeout: 30);
            $setup->mustRun();
            $this->assertSame(5, json_decode($setup->getOutput(), true, flags: JSON_THROW_ON_ERROR)['queued']);
            for ($i = 0; $i < 2; $i++) {
                $processes[$i] = new Process([PHP_BINARY, $fixture, 'work', $database], base_path(), $environment, timeout: 30);
                $processes[$i]->start();
            }
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            }
            $report = new Process([PHP_BINARY, $fixture, 'report', $database], base_path(), $environment, timeout: 10);
            $report->mustRun();
            $result = json_decode($report->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['deliveries' => 1, 'delivered' => 1, 'blocked' => 1, 'pending' => 0, 'heartbeats' => 2], $result, $report->getErrorOutput());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            foreach ([$database, $database.'-wal', $database.'-shm', $database.'.log'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
