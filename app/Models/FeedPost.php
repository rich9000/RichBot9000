<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeedPost extends Model
{
    protected $fillable = [
        'feed_id',
        'user_id',
        'title',
        'body',
        'pinned',
        'pinned_at',
        'published_at',
    ];

    protected $casts = [
        'pinned' => 'boolean',
        'pinned_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOrdered($query, string $sort = 'pinned')
    {
        return match ($sort) {
            'oldest' => $query->orderBy('published_at')->orderBy('id'),
            'title' => $query->orderBy('title')->orderByDesc('id'),
            'newest' => $query->orderByDesc('published_at')->orderByDesc('id'),
            default => $query->orderByDesc('pinned')->orderByDesc('pinned_at')->orderByDesc('published_at')->orderByDesc('id'),
        };
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'feed_id' => $this->feed_id,
            'title' => $this->title,
            'body' => $this->body,
            'pinned' => $this->pinned,
            'pinned_at' => $this->pinned_at,
            'published_at' => $this->published_at,
            'created_at' => $this->created_at,
            'author' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ] : null,
        ];
    }
}
