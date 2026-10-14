<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingRecordingChunk extends Model
{
    protected $fillable = [
        'meeting_recording_id',
        'seq',
        'path',
        'duration_ms',
        'byte_size',
        'received_at',
        'captioned_at',
    ];

    protected $casts = [
        'seq' => 'integer',
        'duration_ms' => 'integer',
        'byte_size' => 'integer',
        'received_at' => 'datetime',
        'captioned_at' => 'datetime',
    ];

    public function recording(): BelongsTo
    {
        return $this->belongsTo(MeetingRecording::class, 'meeting_recording_id');
    }
}
