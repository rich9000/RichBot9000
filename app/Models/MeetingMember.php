<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MeetingMember extends Model
{
    protected $fillable = [
        'meeting_id',
        'user_id',
        'contact_id',
        'name',
        'email',
        'role',
        'invite_token',
        'rsvp',
        'invited_at',
        'joined_at',
        'last_seen_at',
    ];

    protected $casts = [
        'invited_at' => 'datetime',
        'joined_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function recordings(): HasMany
    {
        return $this->hasMany(MeetingRecording::class);
    }

    public function displayName(): string
    {
        return $this->name
            ?: $this->user?->name
            ?: $this->email
            ?: $this->contact?->email
            ?: 'Guest';
    }
}
