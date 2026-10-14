<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiPlaybookStep extends Model
{
    public const KIND_DO = 'do';
    public const KIND_WAVE = 'wave';
    public const KIND_GATE = 'gate';
    public const KIND_JOIN = 'join';

    public const FAIL_STOP = 'stop';
    public const FAIL_CONTINUE = 'continue';

    protected $fillable = [
        'ai_playbook_id',
        'position',
        'kind',
        'wave',
        'label',
        'assistant_id',
        'brief',
        'suggested_tools',
        'on_fail',
    ];

    protected $casts = [
        'suggested_tools' => 'array',
        'position' => 'integer',
        'wave' => 'integer',
    ];

    public function playbook(): BelongsTo
    {
        return $this->belongsTo(AiPlaybook::class, 'ai_playbook_id');
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }
}
