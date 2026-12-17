<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Seconds the bot waits before answering: an instant reply reads as a machine, and the wait
    // lets a burst of messages get one answer.
    'bot' => [
        'reply_delay_min' => (int) env('BOT_REPLY_DELAY_MIN', 8),
        'reply_delay_max' => (int) env('BOT_REPLY_DELAY_MAX', 25),
        // Ceiling of the "digitando…" shown before the answer goes out; 0 turns it off.
        'typing_max_seconds' => (int) env('BOT_TYPING_MAX_SECONDS', 12),
    ],

    'anthropic' => [
        // Platform-wide fallback key used only when an Empresa has no custom anthropic_api_key configured.
        'key' => env('ANTHROPIC_API_KEY'),
        'models' => [
            'fast'    => env('ANTHROPIC_MODEL_FAST', 'claude-haiku-4-5-20251001'),   // keywords, ranking, classificação
            'quality' => env('ANTHROPIC_MODEL_QUALITY', 'claude-sonnet-5-5'),        // mensagens, dossiê
        ],
    ],

    'google_places' => [
        'key' => env('GOOGLE_PLACES_API_KEY'),
    ],

    // Agenda → Google Calendar (OAuth web client; redirect = /calendario/google/retorno).
    'google_calendar' => [
        'client_id'     => env('GOOGLE_CALENDAR_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_CALENDAR_REDIRECT_URI'),
        // Busy times read from Google are reused this long (always read again when booking).
        'freebusy_minutes' => (int) env('GOOGLE_CALENDAR_FREEBUSY_MINUTES', 5),
    ],

    'enrichment' => [
        'top_n'                 => (int) env('ENRICHMENT_TOP_N', 30),        // leads enriched per search, best fit first
        'paid_min_score'        => (int) env('ENRICHMENT_PAID_MIN_SCORE', 70), // fit needed for paid steps (web search, Lookup)
        'web_research'          => (bool) env('ENRICHMENT_WEB_RESEARCH', false),
        'web_research_max_uses' => (int) env('ENRICHMENT_WEB_RESEARCH_MAX_USES', 3),
        // LGPD: partners and contacts of discarded leads are deleted after this many days (leads:purge-discarded).
        'discarded_retention_days' => (int) env('LEAD_DISCARDED_RETENTION_DAYS', 90),
        // Requests per minute to one host while reading lead sites (shared by every worker).
        'per_host_per_minute'   => (int) env('ENRICHMENT_PER_HOST_PER_MINUTE', 30),
    ],

    'cnpj' => [
        // Tried in order: receita (our copy, receita:import), brasilapi, minhareceita.
        'providers' => explode(',', env('CNPJ_PROVIDERS', 'receita,brasilapi,minhareceita')),
        'per_minute' => (int) env('CNPJ_API_PER_MINUTE', 60),   // calls per public API (BrasilAPI, Minha Receita)
    ],

    // Monthly CNPJ open data, imported into the "receita" connection by receita:import.
    'receita' => [
        // {mes} = AAAA-MM. Mirror: https://dados-abertos-rf-cnpj.casadosdados.com.br/arquivos/<date>/ (use --url).
        'base_url'      => env('RECEITA_BASE_URL') ?: 'https://arquivos.receitafederal.gov.br/public.php/dav/files/YggdBLfdninEJX9/{mes}/',
        'ufs'           => array_values(array_filter(array_map('trim', explode(',', strtoupper(env('RECEITA_UFS', 'SC')))))),
        'publish_url'   => env('RECEITA_PUBLISH_URL'),                // receita:publicar writes there
        'auto_import'   => (bool) env('RECEITA_AUTO_IMPORT', true),   // false on a host that only reads a published copy
        'partes'        => (int) env('RECEITA_PARTES', 10),           // Empresas0..9, Estabelecimentos0..9, Socios0..9
        'download_path' => env('RECEITA_DOWNLOAD_PATH', storage_path('app/receita')),
        'keep_zips'     => (bool) env('RECEITA_KEEP_ZIPS', false),    // ≈ 7 GB a month: deleted once read by default
        'memory_limit'  => env('RECEITA_MEMORY_LIMIT', '1G'),         // the accepted cnpj_basico set lives in memory
        // CnpjMatcher by name and address (0-100): accepted at match_min, and only that far ahead of another company.
        'match_min'     => (int) env('RECEITA_MATCH_MIN', 70),
        'match_gap'     => (int) env('RECEITA_MATCH_GAP', 15),
        // A registry phone shared by more unrelated companies than this is an accountant's.
        'shared_phone_max' => (int) env('RECEITA_SHARED_PHONE_MAX', 3),
    ],

    'mapbox' => [
        'token' => env('MAPBOX_TOKEN'),
        'style' => env('MAPBOX_STYLE', 'mapbox/streets-v12'),
    ],

    // WhatsApp: our WuzAPI server (https://github.com/asternic/wuzapi). Every number is an instance
    // (a WuzAPI "user" with its own token) linked as a device by QR code.
    'wuzapi' => [
        'base_url'    => env('WUZAPI_BASE_URL'),
        'admin_token' => env('WUZAPI_ADMIN_TOKEN'),   // creates and deletes instances
        'user_token'  => env('WUZAPI_USER_TOKEN'),    // only for wuzapi:import (an instance created outside the app)
        'webhook_url' => env('WUZAPI_WEBHOOK_URL'),   // public URL of /webhook/wuzapi, reachable from the WuzAPI server
        'timeout'     => (int) env('WUZAPI_TIMEOUT', 20),
    ],

    // Official WhatsApp Cloud API (Meta Graph API) adapter. Independent from WuzAPI: no existing
    // number is migrated automatically. Channels store phone_number_id in provider_account_id and
    // access token in provider_token.
    'whatsapp_cloud' => [
        'base_url'     => env('WHATSAPP_CLOUD_BASE_URL', 'https://graph.facebook.com'),
        'api_version'  => env('WHATSAPP_CLOUD_API_VERSION', 'v25.0'),
        'app_secret'   => env('WHATSAPP_CLOUD_APP_SECRET'),
        'verify_token' => env('WHATSAPP_CLOUD_VERIFY_TOKEN'),
        'timeout'      => (int) env('WHATSAPP_CLOUD_TIMEOUT', 20),
    ],

];
