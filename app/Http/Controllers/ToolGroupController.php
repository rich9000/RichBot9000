<?php

namespace App\Http\Controllers;

use App\Models\ToolGroup;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\Request;

class ToolGroupController extends Controller
{
    public function index(Request $request)
    {
        $groups = ToolGroup::with(['user', 'tools', 'users'])
            ->orderBy('name');
        if (! CatalogAccess::isCatalogAdmin($request->user())) {
            $groups->where('user_id', $request->user()->id);
        }
        $groups = $groups->get();

        return response()->json($groups);
    }

    public function show(Request $request, ToolGroup $toolGroup)
    {
        $this->assertOwn($request, $toolGroup);

        return response()->json($toolGroup->load(['tools', 'users']));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'tool_ids' => 'nullable|array',
            'tool_ids.*' => 'exists:tools,id',
            'type' => 'nullable|string',
        ]);
        $admin = CatalogAccess::isCatalogAdmin($request->user());
        $toolIds = $this->allowedToolIds($request, $validated['tool_ids'] ?? null);

        $group = ToolGroup::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'type' => $admin ? ($validated['type'] ?? ToolGroup::TYPE_TEAM) : ToolGroup::TYPE_PERSONAL,
            'user_id' => $request->user()->id,
        ]);

        if (array_key_exists('tool_ids', $validated)) {
            $group->tools()->sync($toolIds);
        }

        return response()->json($group->load('tools'));
    }

    public function update(Request $request, ToolGroup $toolGroup)
    {
        $this->assertOwn($request, $toolGroup);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'tool_ids' => 'nullable|array',
            'tool_ids.*' => 'exists:tools,id'
        ]);

        $toolGroup->update([
            'name' => $validated['name'],
            'description' => $validated['description']
        ]);

        if (isset($validated['tool_ids'])) {
            $toolGroup->tools()->sync($this->allowedToolIds($request, $validated['tool_ids']));
        }

        return response()->json($toolGroup->load('tools'));
    }

    public function destroy(Request $request, ToolGroup $toolGroup)
    {
        $this->assertOwn($request, $toolGroup);
        $toolGroup->delete();
        return response()->json(['message' => 'Tool group deleted successfully']);
    }

    public function assignUsers(Request $request, ToolGroup $toolGroup)
    {
        if (! CatalogAccess::isCatalogAdmin($request->user())) {
            abort(403, 'Catalog admin required.');
        }
        $validated = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'integer|exists:users,id',
        ]);
        $toolGroup->users()->sync($validated['user_ids']);

        return response()->json($toolGroup->load('users'));
    }

    private function assertOwn(Request $request, ToolGroup $toolGroup): void
    {
        if (CatalogAccess::isCatalogAdmin($request->user())) {
            return;
        }
        if ((int) $toolGroup->user_id !== (int) $request->user()?->id) {
            abort(403, 'You can only change your own tool group.');
        }
    }

    private function allowedToolIds(Request $request, ?array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids ?? [])));
        if (CatalogAccess::isCatalogAdmin($request->user())) {
            return $ids;
        }

        return array_values(array_filter($ids, fn ($id) => CatalogAccess::mayAttachTool($request->user(), $id)));
    }
} 