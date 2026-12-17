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
    'default_bot_return_hours' => (int) env('OPERATIONS_DEFAULT_BOT_RETURN_HOURS', 24),
    'default_meeting_auto_close_hours' => (int) env('OPERATIONS_DEFAULT_MEETING_AUTO_CLOSE_HOURS', 4),
    'owner_whatsapp_alert_cooldown_minutes' => (int) env('OPERATIONS_OWNER_WA_COOLDOWN_MIN', 60),
    'draft_auto_approve_retry_minutes' => 5,
    // An active channel with no webhook in this long is reported as a warning (never as unhealthy:
    // a quiet number is not a broken one).
    'webhook_stale_hours' => (int) env('OPERATIONS_WEBHOOK_STALE_HOURS', 48),
];
