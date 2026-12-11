<?php

/*
 * Speech-to-text of the voice notes contacts send (Claude takes no audio). Both providers speak the
 * same API (POST {base_url}/audio/transcriptions), so switching is TRANSCRIPTION_PROVIDER plus its
 * key. Without a key nothing is transcribed and the bot asks the contact to write instead.
 */
return [

    'provider' => env('TRANSCRIPTION_PROVIDER', 'openai'),

    'providers' => [
        'openai' => [
            'base_url' => 'https://api.openai.com/v1',
            'key'      => env('OPENAI_API_KEY'),
            'model'    => env('TRANSCRIPTION_OPENAI_MODEL', 'gpt-4o-mini-transcribe'),
        ],
        'groq' => [
            'base_url' => 'https://api.groq.com/openai/v1',
            'key'      => env('GROQ_API_KEY'),
            'model'    => env('TRANSCRIPTION_GROQ_MODEL', 'whisper-large-v3-turbo'),
        ],
    ],

    // Longer notes are not sent for transcription: the contact is asked to write.
    'max_seconds' => (int) env('TRANSCRIPTION_MAX_SECONDS', 300),
    'max_bytes'   => (int) env('TRANSCRIPTION_MAX_BYTES', 5 * 1024 * 1024),
];
