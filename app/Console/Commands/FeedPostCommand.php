<?php

namespace App\Console\Commands;

use App\Models\Feed;
use App\Models\FeedPost;
use App\Models\User;
use Illuminate\Console\Command;

class FeedPostCommand extends Command
{
    protected $signature = 'feed:post
        {title : Post title}
        {--feed=updates : Feed slug}
        {--body= : Post body}
        {--pin : Pin this post to the top}
        {--user= : Author user id (defaults to first admin)}';

    protected $description = 'Publish a post to a news feed';

    public function handle(): int
    {
        $feed = Feed::where('slug', $this->option('feed'))->first();
        if (! $feed) {
            $this->error('Unknown feed: '.$this->option('feed'));
            return self::FAILURE;
        }

        $userId = $this->option('user');
        if ($userId) {
            $user = User::find($userId);
        } else {
            $user = User::query()->whereHas('roles', function ($query) {
                $query->whereRaw('LOWER(name) in (?, ?)', ['admin', 'system']);
            })->orderBy('id')->first();
        }

        $pinned = (bool) $this->option('pin');
        $post = FeedPost::create([
            'feed_id' => $feed->id,
            'user_id' => $user?->id,
            'title' => (string) $this->argument('title'),
            'body' => $this->option('body') ?: null,
            'pinned' => $pinned,
            'pinned_at' => $pinned ? now() : null,
            'published_at' => now(),
        ]);

        $this->info("Posted #{$post->id} to {$feed->slug}: {$post->title}");

        return self::SUCCESS;
    }
}
