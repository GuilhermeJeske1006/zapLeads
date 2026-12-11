<?php

return [
    'health_token' => env('OPERATIONS_HEALTH_TOKEN'),
    'require_runtime_health' => env('OPERATIONS_REQUIRE_RUNTIME_HEALTH', true),
    'stale_minutes' => 30,
    'task_stale_minutes' => 180,
    'max_recovery_attempts' => 2,
    'alert_repeat_hours' => 12,
    'heartbeat_queues' => ['default', 'enrichment'],
    'retention_days' => 30,
];
