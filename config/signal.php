<?php

return [
    'binary' => env('SIGNAL_CLI_BIN', '/opt/signal-cli'),
    'data_dir' => env('SIGNAL_CLI_DATA', '/var/lib/signal-cli'),
    'account' => env('SIGNAL_ACCOUNT'),
    'group_name' => env('SIGNAL_GROUP_NAME', 'RichBot9000Admin'),
    'group_id' => env('SIGNAL_GROUP_ID'),
    'socket' => env('SIGNAL_SOCKET', '/run/richbot-signal/socket'),
    'inbox' => storage_path('app/signal/inbox.jsonl'),
    'sender_name' => env('SIGNAL_SENDER_NAME', 'Richbot'),
    'blocked_group_names' => [
        'AiSolutionsKCOfficerChat',
    ],
];
