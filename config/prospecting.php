<?php

return [
    // true: cold prospecting only to numbers with a recorded permission. A revoked one blocks either way.
    'require_permission' => (bool) env('PROSPECTING_REQUIRE_PERMISSION', true),
    'contact_valid_days' => 30,
    // B2B prospecting on legitimate interest (an empresa turns it on in /piloto, recording who and
    // when): a number without a recorded permission may be approached when the lead is a company and
    // the number came from one of these sources (public business listings, the company's own site
    // or registry, its own team, or someone who wrote to us). Partners' other companies are left out.
    'legitimate_interest_origins' => [
        'overture', 'google_places', 'website_tel', 'website_wa_link', 'website_wa_text', 'linktree',
        'cnpj_receita', 'cnpj_receita_mei', 'web_research', 'indicacao', 'ponte_dono', 'manual',
    ],
    // Version of the legitimate interest assessment the empresa confirms: change it with the text.
    'legitimate_interest_version' => env('LEGITIMATE_INTEREST_VERSION', '2026-12-v2'),
    // Version of the text shown on /autorizar/{slug}: change it whenever the text changes.
    'optin_text_version' => env('OPTIN_TEXT_VERSION', '2026-12-v1'),
    // Seconds (min, max) before the bot answers someone asking to sign up, see a demo or talk to the
    // seller; never slower than the empresa's usual delay.
    'urgent_reply_seconds' => [20, 45],
    'human_response_hours' => 4,
    'proposal_follow_up_hours' => 48,
    'max_callback_lateness_hours' => 24,
    // Warm-up of a number's prospecting: cap on its 1st, 2nd, 3rd... sending day, never above the
    // number's daily limit; after the last value the limit applies. Empty = no warm-up.
    'warmup' => array_map('intval', array_values(array_filter(
        array_map('trim', explode(',', (string) env('PROSPECTING_WARMUP', '5,8,10,15,20,25'))), 'strlen'))),
    // A number is paused when under min_rate of its last 7 days' first messages were delivered
    // (only with min_sends of them, and receipts arriving).
    'delivery_brake' => ['min_sends' => 20, 'min_rate' => 0.40],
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
    // Silence in prospect conversations: off (no nudge, no e-mail). true restores the general rule.
    'silence_commercial' => (bool) env('PROSPECTING_SILENCE_COMMERCIAL', false),
    // Prefix of handover protocols ("VED-7KQ2MX"): letters only, up to 6.
    'handoff_protocol_prefix' => env('HANDOFF_PROTOCOL_PREFIX', 'VED'),
];
