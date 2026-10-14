<?php

namespace App\Http\Controllers;

use App\Models\Skill;
use App\Models\SkillGroup;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SkillController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Skill::query()->with('groups:id,name')->orderBy('name');
        if (! $user?->isAdmin()) {
            $query->where('user_id', $user?->id);
        } else {
            $query->with('user:id,name,email');
        }
        if ($request->filled('q')) {
            $needle = (string) $request->input('q');
            $query->where(function ($inner) use ($needle) {
                $inner->where('name', 'like', '%'.$needle.'%')
                    ->orWhere('summary', 'like', '%'.$needle.'%');
            });
        }

        return response()->json($query->limit(200)->get());
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'summary' => 'nullable|string|max:500',
            'body' => 'required|string',
            'status' => 'nullable|in:active,draft',
            'skill_group_id' => 'nullable|integer',
        ]);
        $user = $request->user();
        $skill = Skill::create([
            'user_id' => $user->id,
            'name' => $validated['name'],
            'slug' => $this->uniqueSlug($user->id, $validated['name']),
            'summary' => $validated['summary'] ?? null,
            'body' => $validated['body'],
            'status' => $validated['status'] ?? 'active',
        ]);
        if (! empty($validated['skill_group_id'])) {
            $group = $this->ownGroup($request, (int) $validated['skill_group_id']);
            $group->skills()->syncWithoutDetaching([$skill->id]);
        }

        return response()->json($skill->load('groups:id,name'), 201);
    }

    public function show(Request $request, Skill $skill)
    {
        $this->assertRead($request, $skill);

        return response()->json($skill->load([
            'groups:id,name',
            'assistants:id,name',
        ]));
    }

    public function update(Request $request, Skill $skill)
    {
        $this->assertWrite($request, $skill);
        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'summary' => 'nullable|string|max:500',
            'body' => 'nullable|string',
            'status' => 'nullable|in:active,draft',
        ]);
        if (! empty($validated['name']) && $validated['name'] !== $skill->name) {
            $validated['slug'] = $this->uniqueSlug($skill->user_id, $validated['name'], $skill->id);
        }
        $skill->update(array_filter($validated, fn ($value) => $value !== null));

        return response()->json($skill->fresh()->load('groups:id,name'));
    }

    public function groups(Request $request)
    {
        $user = $request->user();
        $query = SkillGroup::query()->withCount('skills')->orderBy('name');
        if (! $user?->isAdmin()) {
            $query->where('user_id', $user?->id);
        }

        return response()->json($query->get());
    }

    public function storeGroup(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        $group = SkillGroup::create([
            'user_id' => $request->user()->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
        ]);

        return response()->json($group, 201);
    }

    public function updateGroup(Request $request, SkillGroup $skillGroup)
    {
        $this->assertGroup($request, $skillGroup);
        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
        ]);
        $skillGroup->update(array_filter($validated, fn ($value) => $value !== null));

        return response()->json($skillGroup->fresh());
    }

    private function assertRead(Request $request, Skill $skill): void
    {
        $user = $request->user();
        if ($user?->isAdmin() || (int) $skill->user_id === (int) $user?->id) {
            return;
        }
        abort(404);
    }

    private function assertWrite(Request $request, Skill $skill): void
    {
        if ((int) $skill->user_id !== (int) $request->user()?->id && ! $request->user()?->isAdmin()) {
            abort(403, 'You cannot edit this skill.');
        }
    }

    private function assertGroup(Request $request, SkillGroup $group): void
    {
        if ((int) $group->user_id !== (int) $request->user()?->id && ! $request->user()?->isAdmin()) {
            abort(403, 'You cannot edit this group.');
        }
    }

    private function ownGroup(Request $request, int $id): SkillGroup
    {
        $query = SkillGroup::query()->where('id', $id);
        if (! $request->user()?->isAdmin()) {
            $query->where('user_id', $request->user()->id);
        }
        $group = $query->first();
        if (! $group) {
            throw ValidationException::withMessages(['skill_group_id' => 'That group is not available.']);
        }

        return $group;
    }

    private function uniqueSlug(int $userId, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'skill';
        $slug = $base;
        $n = 2;
        while (Skill::query()
            ->where('user_id', $userId)
            ->where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $base.'-'.$n;
            $n++;
        }

        return $slug;
    }
}
