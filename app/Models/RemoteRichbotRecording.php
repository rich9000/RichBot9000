<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RemoteRichbotRecording extends Model
{
    protected $fillable = [
        'remote_richbot_id',
        'segment_id',
        'started_at',
        'duration_ms',
        'live_text',
        'text',
        'text_model',
        'audio_path',
        'audio_bytes',
    ];

    protected $hidden = ['audio_path'];

    protected $appends = ['has_audio'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
        ];
    }

    public function remoteRichbot(): BelongsTo
    {
        return $this->belongsTo(RemoteRichbot::class);
    }

    public function getHasAudioAttribute(): bool
    {
        return $this->audio_path !== null;
    }

    /** The best transcript there is: the archive pass when it ran, else the live pass. */
    public function transcript(): string
    {
        return trim((string) ($this->text ?? $this->live_text ?? ''));
    }
}
