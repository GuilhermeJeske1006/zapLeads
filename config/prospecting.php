<?php

return [
    // true: cold prospecting only to numbers with a recorded permission. A revoked one blocks either way.
    'require_permission' => (bool) env('PROSPECTING_REQUIRE_PERMISSION', true),
    'contact_valid_days' => 30,
    'human_response_hours' => 4,
    'proposal_follow_up_hours' => 48,
    'post_meeting_hours' => 24,
    'max_callback_lateness_hours' => 24,
    // true: the AI keeps a summary of what each lead told us (LeadMemory) and writes the callback message.
    'memoria_ia' => (bool) env('LEAD_MEMORY_AI', true),
    'autopilot_exhausted_days' => max(1, (int) env('AUTOPILOT_EXHAUSTED_DAYS', 30)),
    'autopilot_max_radius_km' => max(5, (int) env('AUTOPILOT_MAX_RADIUS_KM', 50)),
];
