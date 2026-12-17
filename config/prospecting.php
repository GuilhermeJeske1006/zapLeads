<?php

return [
    // true: cold prospecting only to numbers with a recorded permission. A revoked one blocks either way.
    'require_permission' => (bool) env('PROSPECTING_REQUIRE_PERMISSION', true),
    'contact_valid_days' => 30,
    // Version of the text shown on /autorizar/{slug}: change it whenever the text changes.
    'optin_text_version' => env('OPTIN_TEXT_VERSION', '2026-12-v1'),
    'human_response_hours' => 4,
    'proposal_follow_up_hours' => 48,
    'post_meeting_hours' => 24,
    'max_callback_lateness_hours' => 24,
    // true: the AI keeps a summary of what each lead told us (LeadMemory) and writes the callback message.
    'memoria_ia' => (bool) env('LEAD_MEMORY_AI', true),
    'autopilot_exhausted_days' => max(1, (int) env('AUTOPILOT_EXHAUSTED_DAYS', 30)),
    'autopilot_max_radius_km' => max(5, (int) env('AUTOPILOT_MAX_RADIUS_KM', 50)),
    // Cold cadence steps after the first message (FollowUpCadence::STEPS). A step turned off is
    // skipped; after the last active one the cadence ends and the lead is "sem_resposta".
    'cadence' => [
        1 => ['ativo' => (bool) env('PROSPECTING_CADENCE_D2', true)],
        2 => ['ativo' => (bool) env('PROSPECTING_CADENCE_D5', true)],
        3 => ['ativo' => (bool) env('PROSPECTING_CADENCE_D10', false)],
    ],
    // Silence in prospect conversations: off, except while the contact is choosing a time (one
    // take-up after this many hours, no e-mail to the owner). true restores the general rule.
    'silence_commercial' => (bool) env('PROSPECTING_SILENCE_COMMERCIAL', false),
    'silence_choosing_time_hours' => max(1, (int) env('PROSPECTING_SILENCE_CHOOSING_TIME_HOURS', 4)),
    // Prefix of handover protocols ("VED-7KQ2MX"): letters only, up to 6.
    'handoff_protocol_prefix' => env('HANDOFF_PROTOCOL_PREFIX', 'VED'),
];
