<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiJob extends Model
{
    public const STATUS_PLANNING = 'planning';
    public const STATUS_RUNNING = 'running';
    public const STATUS_WAITING_APPROVAL = 'waiting_approval';
    public const STATUS_WAITING_USER = 'waiting_user';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'conversation_id',
        'ai_playbook_id',
        'goal',
        'facts',
        'fired_by',
        'status',
        'current_step_id',
        'result',
    ];

    protected $casts = [
        'facts' => 'array',
        'fired_by' => 'array',
        'result' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function playbook(): BelongsTo
    {
        return $this->belongsTo(AiPlaybook::class, 'ai_playbook_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AiJobStep::class)->orderBy('position');
    }

    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(AiJobStep::class, 'current_step_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [
            self::STATUS_PLANNING,
            self::STATUS_RUNNING,
            self::STATUS_WAITING_APPROVAL,
            self::STATUS_WAITING_USER,
        ], true);
    }
}
