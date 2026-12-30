<?php

return [
    // Global kill switch of the configurable agent engine. Off: every empresa uses the legacy bot,
    // whatever empresas.agent_engine_ativo says. Both must be on for an empresa to use its agent.
    'engine_enabled' => (bool) env('AGENT_ENGINE_ENABLED', false),

    // Dedicated opt-in feature flag for routing prospecting replies through a published "prospeccao"
    // agent adapter (requires both this flag AND empresas.agent_prospecting_ativo = true).
    'prospecting_enabled' => (bool) env('AGENT_PROSPECTING_ENABLED', false),

    // Per-conversation concurrency lock wait window in AutoRespondJob.
    'conversation_lock_seconds' => (int) env('AGENT_CONVERSATION_LOCK_SECONDS', 90),
    'conversation_lock_wait_seconds' => (int) env('AGENT_CONVERSATION_LOCK_WAIT_SECONDS', 10),

    // Per-lead lock: one lead's conversations (front desk, owner) are answered one at a time.
    // Busy past this wait: the job goes back to the queue (20 s, up to 3 times).
    'lead_lock_wait_seconds' => (int) env('AGENT_LEAD_LOCK_WAIT_SECONDS', 15),
];
