<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QueueItem extends Model
{
    protected $fillable = [
        'queue_id',
        'external_id',
        'from_address',
        'subject',
        'received_at',
        'status',
        'conversation_id',
        'result_text',
        'step_results',
        'error',
        'payload',
        'verdict',
        'callback_status',
        'callback_error',
    ];

    protected $casts = [
        'step_results' => 'array',
        'payload' => 'array',
        'verdict' => 'array',
        'received_at' => 'datetime',
    ];

    public function queue(): BelongsTo
    {
        return $this->belongsTo(Queue::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
