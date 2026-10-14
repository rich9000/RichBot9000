<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConversationPath extends Model
{
    protected $fillable = [
        'name',
        'description',
        'nodes',
        'user_id',
        'call_retention_days',
    ];

    protected $casts = [
        'nodes' => 'array',
        'call_retention_days' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }
} 