<?php

namespace App\Http\Controllers;

use App\Models\PageNote;
use Illuminate\Http\Request;

class PageNoteController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = PageNote::query()
            ->with($user?->isAdmin() ? 'user:id,name,email' : 'user:id,name')
            ->orderByDesc('id');
        if (! $user?->isAdmin()) {
            $query->where('user_id', $user?->id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('type')) {
            $type = (string) $request->input('type');
            if ($type === 'bug') {
                $query->whereIn('type', ['bug', 'issue']);
            } else {
                $query->where('type', $type);
            }
        }
        if ($request->filled('page_path')) {
            $path = (string) $request->input('page_path');
            $query->where(function ($inner) use ($path) {
                $inner->where('page_path', $path)
                    ->orWhere('page_path', 'like', $path.'?%');
            });
        }

        return response()->json($query->limit(300)->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'type' => 'required|in:feature,bug,todo,design,note,issue',
            'title' => 'required|string|max:255',
            'body' => 'nullable|string',
            'page_path' => 'nullable|string|max:500',
            'page_url' => 'nullable|string|max:1000',
        ]);
        if (($validated['type'] ?? '') === 'issue') {
            $validated['type'] = 'bug';
        }

        $note = PageNote::create([
            ...$validated,
            'user_id' => $request->user()?->id,
            'status' => 'open',
        ]);

        return response()->json($note->load('user:id,name,email'), 201);
    }

    public function show(Request $request, PageNote $pageNote)
    {
        $this->assertOwn($request, $pageNote);

        return response()->json($pageNote->load($request->user()?->isAdmin() ? 'user:id,name,email' : 'user:id,name'));
    }

    public function update(Request $request, PageNote $pageNote)
    {
        $this->assertOwn($request, $pageNote);
        $validated = $request->validate([
            'status' => 'nullable|in:open,done,dismissed',
            'type' => 'nullable|in:feature,bug,todo,design,note,issue',
            'title' => 'nullable|string|max:255',
            'body' => 'nullable|string',
        ]);
        if (($validated['type'] ?? '') === 'issue') {
            $validated['type'] = 'bug';
        }
        $validated = array_filter($validated, fn ($value) => $value !== null);

        $pageNote->update($validated);

        return response()->json($pageNote->load($request->user()?->isAdmin() ? 'user:id,name,email' : 'user:id,name'));
    }

    private function assertOwn(Request $request, PageNote $pageNote): void
    {
        $user = $request->user();
        if ($user?->isAdmin() || (int) $pageNote->user_id === (int) $user?->id) {
            return;
        }
        abort(403, 'You can only open your own page notes.');
    }
}
