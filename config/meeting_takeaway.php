<?php

return [
    'presets' => [
        'standup' => [
            'label' => 'Standup',
            'description' => 'Blockers, owners, and due dates. Keep minutes short.',
            'prompt' => 'This was a standup. Write short minutes. Call out blockers. Action items must have an owner and a due date when one was said.',
        ],
        'retro' => [
            'label' => 'Retro',
            'description' => 'Keep / drop / try. Action items are experiments.',
            'prompt' => 'This was a retrospective. Structure minutes as keep, drop, and try. Action items are experiments with owners.',
        ],
        'client' => [
            'label' => 'Client recap',
            'description' => 'Decisions and next steps only. No internal asides.',
            'prompt' => 'This was a client meeting. Minutes should be decisions and next steps only. Do not include internal asides.',
        ],
        'hiring' => [
            'label' => 'Hiring',
            'description' => 'Candidates discussed, concerns, follow-ups. Do not invent evaluations.',
            'prompt' => 'This was a hiring discussion. Note candidates discussed, concerns, and follow-ups. Do not invent evaluations that were not said.',
        ],
        'custom' => [
            'label' => 'Custom',
            'description' => 'Use only the extra prompt on this meeting.',
            'prompt' => '',
        ],
    ],
    'system_message' => 'You are the Meeting Takeaway assistant. Write a structured takeaway from the transcripts. Use tools. Do not invent attendees. Prefer dates mentioned in the meeting; otherwise leave due_on null. Always call meeting_minutes_set and create action items that were agreed. Then call meeting_report_finalize.',
    'chunk_max_bytes' => 2_000_000,
    'chunk_max_per_minute' => 20,
];
