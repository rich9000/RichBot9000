<?php

namespace App\Console\Commands;

use App\Models\Feed;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class FeedMakeCommand extends Command
{
    protected $signature = 'feed:make
        {slug : Feed slug}
        {name : Display name}
        {--description= : Short description}
        {--audience=all : all or admin}
        {--home : Show this feed on the user home page}
        {--limit=5 : How many posts to show on home}';

    protected $description = 'Create a news feed';

    public function handle(): int
    {
        $slug = Str::lower((string) $this->argument('slug'));
        if (Feed::where('slug', $slug)->exists()) {
            $this->error("Feed already exists: {$slug}");
            return self::FAILURE;
        }

        $audience = $this->option('audience') === 'admin' ? 'admin' : 'all';
        $feed = Feed::create([
            'slug' => $slug,
            'name' => (string) $this->argument('name'),
            'description' => $this->option('description') ?: null,
            'audience' => $audience,
            'landing_limit' => max(1, min(50, (int) $this->option('limit'))),
            'show_on_home' => (bool) $this->option('home'),
        ]);

        $this->info("Created feed {$feed->slug} ({$feed->name})");

        return self::SUCCESS;
    }
}
