<?php

return [
    // true: cold prospecting only to numbers with a recorded permission. A revoked one blocks either way.
    'require_permission' => (bool) env('PROSPECTING_REQUIRE_PERMISSION', false),
    'contact_valid_days' => 30,
    'human_response_hours' => 4,
    'proposal_follow_up_hours' => 48,
    'post_meeting_hours' => 24,
    'max_callback_lateness_hours' => 24,
];
