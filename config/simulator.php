<?php

/*
 * Prospecting simulator (/simulador): the real funnel on a throwaway SQLite database per empresa,
 * with a fake WhatsApp. Nothing is sent and nothing touches the real data; Claude calls are real
 * and billed. On by default only in local.
 */
return [
    'enabled' => (bool) env('SIMULATOR_ENABLED', env('APP_ENV') === 'local'),

    // One file per empresa: empresa-{id}.sqlite
    'path' => storage_path('app/simulador'),
];
