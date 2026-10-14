<?php

return [

    'enabled' => filter_var(env('TOKEN_BUDGET_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'default_monthly_allotment' => (int) env('TOKEN_BUDGET_MONTHLY', 100000),

    'unlimited_roles' => ['admin', 'system'],

    'equivalents' => [
        'image' => (int) env('TOKEN_BUDGET_IMAGE_TOKENS', 4000),
        'audio_ms' => (int) env('TOKEN_BUDGET_AUDIO_MS_TOKENS', 16),
    ],

    'packs' => [
        'starter' => [
            'id' => 'starter',
            'name' => 'Starter',
            'tokens' => 100000,
            'price_cents' => 500,
        ],
        'standard' => [
            'id' => 'standard',
            'name' => 'Standard',
            'tokens' => 500000,
            'price_cents' => 2000,
        ],
        'plus' => [
            'id' => 'plus',
            'name' => 'Plus',
            'tokens' => 2000000,
            'price_cents' => 5000,
        ],
    ],

];
