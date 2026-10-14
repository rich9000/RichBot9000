<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiJobStep extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_WAITING_APPROVAL = 'waiting_approval';
    public const STATUS_WAITING_USER = 'waiting_user';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    public const KIND_DO = 'do';
    public const KIND_WAVE = 'wave';
    public const KIND_GATE = 'gate';
    public const KIND_JOIN = 'join';

    public const FAIL_STOP = 'stop';
    public const FAIL_CONTINUE = 'continue';

    protected $fillable = [
        'ai_job_id',
        'position',
        'kind',
        'wave',
        'label',
        'assistant_id',
        'brief',
        'on_fail',
        'status',
        'result',
        'tool_approval_id',
    ];

    protected $casts = [
        'result' => 'array',
        'position' => 'integer',
        'wave' => 'integer',
    ];

    public function isWork(): bool
    {
        return in_array($this->kind ?: self::KIND_DO, [self::KIND_DO, self::KIND_WAVE], true);
    }

    public function isGate(): bool
    {
        return ($this->kind ?: self::KIND_DO) === self::KIND_GATE;
    }

    public function isJoin(): bool
    {
        return ($this->kind ?: self::KIND_DO) === self::KIND_JOIN;
    }

    public function continuesOnFail(): bool
    {
        return ($this->on_fail ?: self::FAIL_STOP) === self::FAIL_CONTINUE;
    }

    public function isTerminal(): bool
    {
        if ($this->status === self::STATUS_DONE) {
            return true;
        }

        return $this->status === self::STATUS_FAILED && $this->continuesOnFail();
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(AiJob::class, 'ai_job_id');
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(ToolApproval::class, 'tool_approval_id');
    }
}
