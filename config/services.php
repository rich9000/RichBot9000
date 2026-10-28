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
    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
    ],
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Phone admin mode: callers whose number matches one of these users' phone_number.
    'admin_caller' => [
        'user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('ADMIN_CALLER_USER_IDS', ''))))),
        'assistant_id' => env('ADMIN_CALLER_ASSISTANT_ID') ? (int) env('ADMIN_CALLER_ASSISTANT_ID') : null,
        // Admin modes a verified call can switch between, as "name=assistant_id,...".
        'modes' => collect(explode(',', (string) env('ADMIN_CALLER_MODES', '')))
            ->map(fn ($pair) => array_map('trim', explode('=', $pair, 2)))
            ->filter(fn ($pair) => count($pair) === 2 && $pair[0] !== '' && (int) $pair[1] > 0)
            ->mapWithKeys(fn ($pair) => [strtolower($pair[0]) => (int) $pair[1]])
            ->all(),
        // Switch right away when the number matches and the carrier attested it (STIR/SHAKEN "A").
        // Otherwise Morgan calls the number on file back.
        'trust_attested' => (bool) env('ADMIN_CALLER_TRUST_ATTESTED', true),
        'callback_delay_seconds' => (int) env('ADMIN_CALLER_CALLBACK_DELAY', 20),
        'callback_cooldown_minutes' => (int) env('ADMIN_CALLER_CALLBACK_COOLDOWN', 3),
    ],

    'twilio' => [
        //'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_TOKEN'),
        // Used during an auth-token rotation; Twilio signs with the primary.
        'secondary_token' => env('TWILIO_SECONDARY_TOKEN'),
        'from' => env('TWILIO_FROM'),
        // Webhook signature checks: log (default, never blocks), enforce, or off.
        'verify' => env('TWILIO_VERIFY', 'log'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'organization' => env('OPENAI_ORGANIZATION'),
    ],

    'llm' => [
        'provider' => env('LLM_PROVIDER', 'openai'),
        'model' => env('LLM_BUDGET_MODEL', 'gpt-4o-mini'),
    ],

    'cortana' => [
        'base_url' => env('CORTANA_BASE_URL', 'https://cortana.obiwan-home.net/v1'),
        'api_key' => env('CORTANA_API_KEY'),
        'user_id' => env('CORTANA_USER_ID'),
        'username' => env('CORTANA_USERNAME'),
        'password' => env('CORTANA_PASSWORD'),
        'cf_access_client_id' => env('CF_ACCESS_CLIENT_ID'),
        'cf_access_client_secret' => env('CF_ACCESS_CLIENT_SECRET'),
    ],

    // Office PC Ollama, reached only after that PC opens the SSH reverse tunnel.
    'rich_office' => [
        'base_url' => env('RICH_OFFICE_BASE_URL', 'http://127.0.0.1:11434/v1'),
        'api_key' => env('RICH_OFFICE_API_KEY', 'ollama'),
    ],

    // Speech-to-text source: openai, cortana, or rich_office.
    'whisper' => [
        'provider' => env('WHISPER_PROVIDER', 'rich_office'),
        'base_url' => env('WHISPER_BASE_URL', 'http://127.0.0.1:18765'),
        'api_key' => env('WHISPER_API_KEY'),
        'model' => env('WHISPER_MODEL', 'whisper-1'),
    ],

    'rainbow' => [
        'api_url' => env('RAINBOW_API_URL', 'https://dash.rainbowtel.net'),
        'api_token' => env('RAINBOW_API_TOKEN'),
    ],

    'ais_crm' => [
        'url' => env('AIS_CRM_URL', 'https://aisolutionskc.com'),
        'token' => env('AIS_CRM_TOKEN'),
    ],

    'mail_portal' => [
        'url' => env('MAIL_PORTAL_API_URL', 'https://admin.richbot9000.com:4443/api/v1'),
        'token' => env('MAIL_PORTAL_TOKEN'),
        'domains' => env('MAIL_PORTAL_DOMAINS', 'richbot9000.com'),
        'verify' => env('MAIL_PORTAL_VERIFY_SSL', true),
    ],

];
