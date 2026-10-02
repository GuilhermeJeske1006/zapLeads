<?php

namespace Tests\Feature\Receita;

use App\Jobs\ImportReceitaJob;
use App\Services\Receita\ReceitaDownloader;
use App\Services\Receita\ReceitaImporter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class ImportReceitaJobTest extends TestCase
{
    public function test_always_goes_to_the_receita_connection(): void
    {
        Queue::fake();

        ImportReceitaJob::dispatch();

        // The default connection's retry_after (240 s) would run an hours-long import twice.
        Queue::assertPushed(ImportReceitaJob::class, fn (ImportReceitaJob $job) => $job->connection === 'receita' && $job->queue === 'receita');
    }

    public function test_is_scheduled_monthly(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === ImportReceitaJob::class);

        $this->assertNotNull($event);
        $this->assertSame('0 3 20 * *', $event->expression);
    }

    public function test_imports_the_newest_month_for_the_configured_states(): void
    {
        config(['services.receita.ufs' => ['sc', 'PR']]);
        $this->mock(ReceitaDownloader::class, fn (MockInterface $m) => $m->shouldReceive('latestMonth')->andReturn('2026-09'));
        $this->mock(ReceitaImporter::class, function (MockInterface $m) {
            $m->shouldReceive('isCurrent')->with('2026-09', ['PR', 'SC'])->andReturnFalse();
            $m->shouldReceive('import')->once()->with('2026-09', ['PR', 'SC'])->andReturn(['segundos' => 1, 'arquivos' => []]);
        });

        app()->call([new ImportReceitaJob, 'handle']);
    }

    public function test_skips_a_month_already_loaded(): void
    {
        $this->mock(ReceitaDownloader::class, fn (MockInterface $m) => $m->shouldReceive('latestMonth')->andReturn('2026-09'));
        $this->mock(ReceitaImporter::class, function (MockInterface $m) {
            $m->shouldReceive('isCurrent')->andReturnTrue();
            $m->shouldNotReceive('import');
        });

        app()->call([new ImportReceitaJob, 'handle']);
    }
}
