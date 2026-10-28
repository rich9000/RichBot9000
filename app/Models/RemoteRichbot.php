<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RemoteRichbot extends Model
{
    use HasFactory;

    protected $fillable = [
        'remote_richbot_id',
        'name',
        'location',
        'status',
        'last_seen',
        'user_id',
        'assistant_id',
        'settings',
        'device_secret_hash',
        'pairing_code',
        'claimed_at',
        'client_info',
    ];

    protected $hidden = [
        'device_secret_hash',
        'pairing_code',
    ];

    protected $casts = [
        'last_seen' => 'datetime',
        'claimed_at' => 'datetime',
        'settings' => 'array',
        'client_info' => 'array',
    ];

    /**
     * Enrolled headless devices log in with their own secret instead of a user token.
     */
    public function isHeadless(): bool
    {
        return $this->device_secret_hash !== null;
    }

    public function assistant()
    {
        return $this->belongsTo(Assistant::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Relationships
    public function media()
    {
        return $this->hasMany(Media::class);
    }

    public function commands()
    {
        return $this->hasMany(Command::class);
    }

    public function events()
    {
        return $this->hasMany(Event::class);
    }

    public function mediaTriggers()
    {
        return $this->hasMany(MediaTrigger::class,'richbot_id');
    }

    public function recordings()
    {
        return $this->hasMany(RemoteRichbotRecording::class);
    }

    public function heartbeatStatus(): string
    {
        if ($this->last_seen && $this->last_seen->greaterThan(now()->subMinutes(3))) {
            return 'online';
        }

        return 'offline';
    }

    public function applyHeartbeat(): void
    {
        $next = $this->heartbeatStatus();
        if ($this->status !== $next) {
            $this->status = $next;
            $this->save();
        }
    }
}
