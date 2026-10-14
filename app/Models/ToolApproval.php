<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ToolApproval extends Model
{
    protected $fillable = [
        'user_id',
        'conversation_id',
        'assistant_id',
        'tool_id',
        'tool_name',
        'arguments',
        'path_state_key',
        'status',
        'result',
        'resolved_by',
        'resolved_at',
        'reject_reason',
    ];

    protected $casts = [
        'arguments' => 'array',
        'result' => 'array',
        'resolved_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(Tool::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }
}
