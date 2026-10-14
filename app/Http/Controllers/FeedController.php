<?php

namespace App\Http\Controllers;

use App\Models\Feed;
use App\Models\FeedPost;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class FeedController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $home = $request->boolean('home');

        $feeds = Feed::query()
            ->orderBy('name')
            ->get()
            ->filter(fn (Feed $feed) => $feed->visibleTo($user));

        if ($home) {
            $feeds = $feeds->filter(fn (Feed $feed) => $feed->show_on_home);
        }

        return response()->json($feeds->values()->map(function (Feed $feed) use ($user, $home) {
            if ($home) {
                $feed->setRelation('posts', $this->postQuery($feed)->ordered('pinned')->limit($feed->landing_limit ?: 5)->get());
            }

            return $feed->toApi($user, $home);
        }));
    }

    public function store(Request $request)
    {
        $this->assertAdmin($request);

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:64', 'alpha_dash', 'unique:feeds,slug'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'audience' => ['nullable', Rule::in(['all', 'admin'])],
            'landing_limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'show_on_home' => ['nullable', 'boolean'],
        ]);

        $feed = Feed::create([
            'slug' => Str::lower($validated['slug']),
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'audience' => $validated['audience'] ?? 'all',
            'landing_limit' => $validated['landing_limit'] ?? 5,
            'show_on_home' => $validated['show_on_home'] ?? false,
        ]);

        return response()->json($feed->toApi($request->user()), 201);
    }

    public function show(Request $request, string $slug)
    {
        $feed = $this->feedFor($request, $slug);

        return response()->json($feed->toApi($request->user()));
    }

    public function update(Request $request, string $slug)
    {
        $this->assertAdmin($request);
        $feed = $this->feedFor($request, $slug);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'audience' => ['nullable', Rule::in(['all', 'admin'])],
            'landing_limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'show_on_home' => ['nullable', 'boolean'],
        ]);

        $feed->update(array_filter($validated, fn ($value) => $value !== null));

        return response()->json($feed->fresh()->toApi($request->user()));
    }

    public function posts(Request $request, string $slug)
    {
        $feed = $this->feedFor($request, $slug);
        $query = $this->postQuery($feed);

        if ($request->filled('q')) {
            $q = (string) $request->input('q');
            $query->where(function ($inner) use ($q) {
                $inner->where('title', 'like', '%'.$q.'%')
                    ->orWhere('body', 'like', '%'.$q.'%');
            });
        }

        if ($request->boolean('pinned')) {
            $query->where('pinned', true);
        }

        $sort = $request->boolean('home') ? 'pinned' : (string) $request->input('sort', 'pinned');
        $query->ordered($sort);

        $limit = $request->boolean('home')
            ? ($feed->landing_limit ?: 5)
            : min(200, max(1, (int) $request->input('limit', 100)));

        $posts = $query->limit($limit)->get();

        return response()->json([
            'feed' => $feed->toApi($request->user()),
            'posts' => $posts->map(fn (FeedPost $post) => $post->toApi())->values(),
        ]);
    }

    public function storePost(Request $request, string $slug)
    {
        $this->assertAdmin($request);
        $feed = $this->feedFor($request, $slug);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string'],
            'pinned' => ['nullable', 'boolean'],
        ]);

        $pinned = (bool) ($validated['pinned'] ?? false);
        $post = FeedPost::create([
            'feed_id' => $feed->id,
            'user_id' => $request->user()?->id,
            'title' => $validated['title'],
            'body' => $validated['body'] ?? null,
            'pinned' => $pinned,
            'pinned_at' => $pinned ? now() : null,
            'published_at' => now(),
        ]);

        return response()->json($post->load('user:id,name')->toApi(), 201);
    }

    public function updatePost(Request $request, string $slug, FeedPost $post)
    {
        $this->assertAdmin($request);
        $feed = $this->feedFor($request, $slug);
        abort_unless($post->feed_id === $feed->id, 404);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string'],
            'pinned' => ['nullable', 'boolean'],
        ]);

        if (array_key_exists('pinned', $validated) && $validated['pinned'] !== null) {
            $post->pinned = (bool) $validated['pinned'];
            $post->pinned_at = $post->pinned ? ($post->pinned_at ?: now()) : null;
        }
        if (array_key_exists('title', $validated) && $validated['title'] !== null) {
            $post->title = $validated['title'];
        }
        if (array_key_exists('body', $validated)) {
            $post->body = $validated['body'];
        }
        $post->save();

        return response()->json($post->load('user:id,name')->toApi());
    }

    public function destroyPost(Request $request, string $slug, FeedPost $post)
    {
        $this->assertAdmin($request);
        $feed = $this->feedFor($request, $slug);
        abort_unless($post->feed_id === $feed->id, 404);
        $post->delete();

        return response()->json(['ok' => true]);
    }

    private function feedFor(Request $request, string $slug): Feed
    {
        $feed = Feed::where('slug', $slug)->firstOrFail();
        abort_unless($feed->visibleTo($request->user()), 404);

        return $feed;
    }

    private function postQuery(Feed $feed)
    {
        return FeedPost::query()
            ->with('user:id,name')
            ->where('feed_id', $feed->id)
            ->whereNotNull('published_at');
    }

    private function assertAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403);
    }
}
