<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Feed extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'audience',
        'landing_limit',
        'show_on_home',
    ];

    protected $casts = [
        'landing_limit' => 'integer',
        'show_on_home' => 'boolean',
    ];

    public function posts(): HasMany
    {
        return $this->hasMany(FeedPost::class);
    }

    public function visibleTo(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->audience === 'admin') {
            return $user->isAdmin();
        }

        return true;
    }

    public function toApi(?User $user = null, bool $withPosts = false): array
    {
        $payload = [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'audience' => $this->audience,
            'landing_limit' => $this->landing_limit,
            'show_on_home' => $this->show_on_home,
            'can_post' => (bool) $user?->isAdmin(),
        ];

        if ($withPosts) {
            $payload['posts'] = $this->relationLoaded('posts')
                ? $this->posts->map(fn (FeedPost $post) => $post->toApi())->values()->all()
                : [];
        }

        return $payload;
    }
}
