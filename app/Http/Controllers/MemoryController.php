<?php

namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\Memory;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\Request;

/**
 * Memories page: list, search, add, edit, and delete the key/value pairs assistants remember.
 * Users see their own account's memories. Admins can pick another account with ?user_id.
 */
class MemoryController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:191',
            'in' => 'nullable|in:name,value,both',
            'scope' => 'nullable|in:all,account,assistant',
            'assistant_id' => 'nullable|integer',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'user_id' => 'nullable|integer',
        ]);
        $owner = $this->owner($request, $validated['user_id'] ?? null);
        $query = Memory::query()->where('user_id', $owner->id);

        $scope = $validated['scope'] ?? 'all';
        if ($scope === 'account') {
            $query->where('assistant_id', Memory::ACCOUNT);
        } elseif ($scope === 'assistant') {
            $query->where('assistant_id', '>', Memory::ACCOUNT);
        }
        if (! empty($validated['assistant_id'])) {
            $query->where('assistant_id', (int) $validated['assistant_id']);
        }
        if (filled($validated['q'] ?? null)) {
            $query->matching(trim($validated['q']), $validated['in'] ?? 'both');
        }

        $page = $query->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 25));
        $assistantIds = Memory::query()->where('user_id', $owner->id)->where('assistant_id', '>', 0)
            ->distinct()->pluck('assistant_id');
        $names = Assistant::query()->whereIn('id', $assistantIds->merge(collect($page->items())->pluck('saved_by_assistant_id'))->filter()->unique())
            ->pluck('name', 'id');

        return response()->json([
            'memories' => collect($page->items())->map(fn (Memory $m) => $this->present($m, $names))->values(),
            'assistants' => $assistantIds->map(fn ($id) => ['id' => (int) $id, 'name' => $names[$id] ?? 'Assistant '.$id])->values(),
            'account' => ['id' => $owner->id, 'name' => $owner->name],
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:191',
            'value' => 'required|string|max:20000',
            'assistant_id' => 'nullable|integer|exists:assistants,id',
            'user_id' => 'nullable|integer',
        ]);
        $owner = $this->owner($request, $validated['user_id'] ?? null);
        $assistantId = (int) ($validated['assistant_id'] ?? 0);
        if ($assistantId && ! CatalogAccess::mayUseAssistant($request->user(), Assistant::query()->find($assistantId))) {
            abort(403, 'You cannot use that assistant.');
        }
        $name = trim(preg_replace('/\s+/', ' ', $validated['name']));
        $memory = Memory::query()->updateOrCreate(
            ['user_id' => $owner->id, 'assistant_id' => $assistantId, 'name' => $name],
            ['value' => $validated['value']]
        );

        return response()->json($this->present($memory->fresh(), $this->assistantNames([$memory])), 201);
    }

    public function update(Request $request, Memory $memory)
    {
        $this->authorizeMemory($request, $memory);
        $validated = $request->validate([
            'name' => 'nullable|string|max:191',
            'value' => 'required|string|max:20000',
        ]);
        if (filled($validated['name'] ?? null)) {
            $name = trim(preg_replace('/\s+/', ' ', $validated['name']));
            $taken = Memory::query()->where('user_id', $memory->user_id)->where('assistant_id', $memory->assistant_id)
                ->where('name', $name)->whereKeyNot($memory->id)->exists();
            if ($taken) {
                return response()->json(['message' => 'Another memory already uses that name.'], 422);
            }
            $memory->name = $name;
        }
        $memory->value = $validated['value'];
        $memory->save();

        return response()->json($this->present($memory, $this->assistantNames([$memory])));
    }

    public function destroy(Request $request, Memory $memory)
    {
        $this->authorizeMemory($request, $memory);
        $memory->delete();

        return response()->json(null, 204);
    }

    /**
     * The signed-in user's account, or another one for admins.
     */
    private function owner(Request $request, $userId): User
    {
        $user = $request->user();
        if ($userId && (int) $userId !== (int) $user->id) {
            abort_unless(CatalogAccess::isCatalogAdmin($user), 403);

            return User::query()->findOrFail((int) $userId);
        }

        return $user;
    }

    private function authorizeMemory(Request $request, Memory $memory): void
    {
        $user = $request->user();
        if ((int) $memory->user_id !== (int) $user->id && ! CatalogAccess::isCatalogAdmin($user)) {
            abort(404);
        }
    }

    private function assistantNames(array $memories)
    {
        $ids = collect($memories)->flatMap(fn (Memory $m) => [$m->assistant_id, $m->saved_by_assistant_id])->filter()->unique();

        return Assistant::query()->whereIn('id', $ids)->pluck('name', 'id');
    }

    private function present(Memory $memory, $names): array
    {
        return [
            'id' => $memory->id,
            'name' => $memory->name,
            'value' => $memory->value,
            'scope' => $memory->label(),
            'assistant' => $memory->assistant_id ? ['id' => $memory->assistant_id, 'name' => $names[$memory->assistant_id] ?? 'Assistant '.$memory->assistant_id] : null,
            'saved_by' => $memory->saved_by_assistant_id ? ($names[$memory->saved_by_assistant_id] ?? 'Assistant '.$memory->saved_by_assistant_id) : null,
            'conversation_id' => $memory->conversation_id,
            'updated_at' => $memory->updated_at?->toIso8601String(),
        ];
    }
}
