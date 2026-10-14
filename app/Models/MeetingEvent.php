<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingEvent extends Model
{
    protected $fillable = [
        'meeting_id',
        'type',
        'agenda_item_id',
        'slide_id',
        'payload',
        'at',
    ];

    protected $casts = [
        'payload' => 'array',
        'at' => 'datetime',
    ];

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }
}
