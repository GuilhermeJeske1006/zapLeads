<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Channel link state (WuzAPI, in case a webhook was missed) and opt-out rate: pauses prospecting on numbers at risk.
Schedule::command('whatsapp:check-channels')->hourly()->withoutOverlapping();
