<?php

use App\Jobs\ImportReceitaJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Channel link state (WuzAPI, in case a webhook was missed) and opt-out rate: pauses prospecting on numbers at risk.
Schedule::command('whatsapp:check-channels')->hourly()->withoutOverlapping();

// Autopilot: queues the day's first messages and searches for more leads (empresas that turned it on).
Schedule::command('autopilot:run')->everyTenMinutes()->withoutOverlapping();

Schedule::command('meetings:remind')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('messages:reconcile-unknown')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('callbacks:send')->everyMinute()->withoutOverlapping();
Schedule::command('conversations:silence')->everyMinute()->withoutOverlapping();
Schedule::command('automated-replies:recover')->everyMinute()->withoutOverlapping();

// CNPJ open data: the Receita publishes around the 12th; on the 20th the month is out. Runs on the
// "receita" queue (php artisan queue:work receita --queue=receita --timeout=14400).
Schedule::job(new ImportReceitaJob)->monthlyOn(20, '03:00')->withoutOverlapping()
    ->when(fn () => config('services.receita.auto_import'));

// Places for prospecting (Overture Maps): released monthly around the 18th; skipped when already loaded.
Schedule::command('places:import')->monthlyOn(25, '02:00')->withoutOverlapping()
    ->when(fn () => config('places.provider') === 'overture' && config('places.auto_import'));

// LGPD: personal data of leads discarded more than LEAD_DISCARDED_RETENTION_DAYS (90) ago.
Schedule::command('leads:purge-discarded')->dailyAt('04:30')->withoutOverlapping();

// Independent heartbeat jobs verify that the scheduler and both commercial queues make progress.
Schedule::command('operations:heartbeat')->everyMinute()->withoutOverlapping();
Schedule::command('autopilot:supervise')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('opportunities:reconcile')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('journey:run')->everyMinute()->withoutOverlapping();
Schedule::command('handoff:escalate')->everyTenMinutes()->withoutOverlapping();
Schedule::command('integration:retry')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('operations:digest')->hourly()->withoutOverlapping();
Schedule::command('operations:self-test')->dailyAt('05:15')->withoutOverlapping();
Schedule::command('operations:prune')->dailyAt('04:45')->withoutOverlapping();

// White-label custom domains: checks DNS ownership drift and TLS renewal without takeover risk.
Schedule::command('domains:refresh')->hourly()->withoutOverlapping()
    ->when(fn () => (bool) config('domains.enabled'));

// Versioned workflows (waiting resume_at) and knowledge document retention policy.
Schedule::command('workflows:resume-due')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => app(\App\Services\Tools\ToolExecutor::class)->recoverInterrupted())
    ->name('tools:recover-interrupted')->everyMinute()->withoutOverlapping();
Schedule::command('knowledge:purge-expired')->dailyAt('04:40')->withoutOverlapping();
