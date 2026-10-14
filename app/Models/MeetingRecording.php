<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeetingRecording extends Model
{
    protected $fillable = [
        'meeting_id',
        'user_id',
        'meeting_member_id',
        'kind',
        'status',
        'file_path',
        'duration',
        'transcription',
        'live_transcript',
        'audio_file_id',
        'started_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'duration' => 'integer',
    ];

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(MeetingMember::class, 'meeting_member_id');
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(MeetingRecordingChunk::class)->orderBy('seq');
    }
}
