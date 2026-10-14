<?php
namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\McpServer;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpServerService;
use Illuminate\Http\Request;

class AssistantController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        if ($user && CatalogAccess::isCatalogAdmin($user) && ! $request->boolean('mine')) {
            $assistants = Assistant::with(['tools', 'model'])->get();
        } else {
            $assistants = CatalogAccess::usableAssistantsQuery($user)->get()->unique('id')->values();
        }

        foreach ($assistants as $assistant) {
            $assistant->toolJson = $assistant->toolJson();
            $assistant->readonly = CatalogAccess::isReadonlyAssistant($user, $assistant);
        }

        return response()->json(['assistants' => $assistants->toArray()]);
    }

    public function show(Request $request, $id)
    {
        $assistant = Assistant::with(['tools.parameters', 'tools.groups', 'model', 'successAssistant:id,name', 'failAssistant:id,name'])->findOrFail($id);
        if (! CatalogAccess::mayUseAssistant($request->user(), $assistant)) {
            abort(403);
        }
        $assistant->toolJson = $assistant->toolJson();
        $assistant->readonly = CatalogAccess::isReadonlyAssistant($request->user(), $assistant);
        $assistant->owned = (int) $assistant->user_id === (int) $request->user()->id;

        return response()->json($assistant);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'system_message' => 'required|string',
            'model_id' => 'required|exists:models,id',
            'success_tool_id' => 'nullable|exists:tools,id',
            'success_assistant_id' => 'nullable|exists:assistants,id',
            'fail_tool_id' => 'nullable|exists:tools,id',
            'fail_assistant_id' => 'nullable|exists:assistants,id',
            'type' => 'nullable|string|max:50',
            'interactive' => 'nullable|boolean',
            'is_public' => 'nullable|boolean',
            'tool_ids' => 'nullable|array',
            'tool_ids.*' => 'integer|exists:tools,id',
            'tool_approval_ids' => 'nullable|array',
            'tool_approval_ids.*' => 'integer|exists:tools,id',
        ]);

        $isPublic = CatalogAccess::isCatalogAdmin($user) ? (bool) ($validatedData['is_public'] ?? false) : false;

        $assistant = Assistant::create([
            'name' => $validatedData['name'],
            'system_message' => $validatedData['system_message'],
            'user_id' => $user->id,
            'model_id' => $validatedData['model_id'],
            'success_tool_id' => $validatedData['success_tool_id'] ?? null,
            'success_assistant_id' => $validatedData['success_assistant_id'] ?? null,
            'fail_tool_id' => $validatedData['fail_tool_id'] ?? null,
            'fail_assistant_id' => $validatedData['fail_assistant_id'] ?? null,
            'type' => $validatedData['type'] ?? '',
            'interactive' => $validatedData['interactive'] ?? false,
            'is_public' => $isPublic,
        ]);

        if ($request->has('tool_ids')) {
            $this->syncTools($user, $assistant, $request->input('tool_ids', []), $request->input('tool_approval_ids'));
        }

        return response()->json(['message' => 'Assistant created successfully', 'assistant' => $assistant->load('tools')], 201);
    }

    public function update(Request $request, $id)
    {
        $assistant = Assistant::findOrFail($id);
        $user = $request->user();
        $this->assertCanMutate($user, $assistant);

        $validatedData = $request->validate([
            'name' => 'sometimes|string|max:255',
            'system_message' => 'sometimes|string',
            'model_id' => 'sometimes|exists:models,id',
            'success_tool_id' => 'nullable|exists:tools,id',
            'success_assistant_id' => 'nullable|exists:assistants,id',
            'fail_tool_id' => 'nullable|exists:tools,id',
            'fail_assistant_id' => 'nullable|exists:assistants,id',
            'type' => 'nullable|string|max:50',
            'interactive' => 'nullable|boolean',
            'is_public' => 'nullable|boolean',
            'tool_ids' => 'nullable|array',
            'tool_ids.*' => 'integer|exists:tools,id',
            'tool_approval_ids' => 'nullable|array',
            'tool_approval_ids.*' => 'integer|exists:tools,id',
        ]);

        $isPublic = $assistant->is_public;
        if (array_key_exists('is_public', $validatedData)) {
            $isPublic = CatalogAccess::isCatalogAdmin($user) ? (bool) $validatedData['is_public'] : $assistant->is_public;
        }

        $assistant->update([
            'name' => $validatedData['name'] ?? $assistant->name,
            'system_message' => $validatedData['system_message'] ?? $assistant->system_message,
            'model_id' => $validatedData['model_id'] ?? $assistant->model_id,
            'success_tool_id' => array_key_exists('success_tool_id', $validatedData) ? $validatedData['success_tool_id'] : $assistant->success_tool_id,
            'success_assistant_id' => $validatedData['success_assistant_id'] ?? $assistant->success_assistant_id,
            'fail_tool_id' => array_key_exists('fail_tool_id', $validatedData) ? $validatedData['fail_tool_id'] : $assistant->fail_tool_id,
            'fail_assistant_id' => $validatedData['fail_assistant_id'] ?? $assistant->fail_assistant_id,
            'type' => $validatedData['type'] ?? $assistant->type,
            'interactive' => $validatedData['interactive'] ?? $assistant->interactive,
            'is_public' => $isPublic,
        ]);

        if ($request->has('tool_ids')) {
            $this->syncTools($user, $assistant, $request->input('tool_ids', []), $request->input('tool_approval_ids'));
        }

        return response()->json(['message' => 'Assistant updated successfully', 'assistant' => $assistant->load('tools')]);
    }

    public function destroy(Request $request, $id)
    {
        $assistant = Assistant::findOrFail($id);
        $this->assertCanMutate($request->user(), $assistant);
        $assistant->delete();

        return response()->json(['message' => 'Assistant deleted successfully']);
    }

    public function addTool(Request $request, $id)
    {
        return $this->updateTools($request, $id);
    }

    public function updateTools(Request $request, $id)
    {
        $assistant = Assistant::findOrFail($id);
        $user = $request->user();
        $this->assertCanMutate($user, $assistant);

        $validatedData = $request->validate([
            'tool_ids' => 'required|array',
            'tool_ids.*' => 'exists:tools,id',
            'tool_approval_ids' => 'nullable|array',
            'tool_approval_ids.*' => 'integer|exists:tools,id',
        ]);

        $this->syncTools($user, $assistant, $validatedData['tool_ids'], $request->input('tool_approval_ids'));

        return response()->json(['message' => 'Tools added successfully', 'assistant' => $assistant->load('tools')]);
    }

    private function assertCanMutate($user, Assistant $assistant): void
    {
        if (CatalogAccess::isCatalogAdmin($user)) {
            return;
        }
        if ((int) $assistant->user_id !== (int) $user->id) {
            abort(403, 'You can only edit assistants you own.');
        }
    }

    private function syncTools($user, Assistant $assistant, array $toolIds, ?array $approvalIds = null): void
    {
        if (! CatalogAccess::isCatalogAdmin($user)) {
            foreach ($toolIds as $toolId) {
                if (! CatalogAccess::mayAttachTool($user, (int) $toolId)) {
                    abort(403, 'You cannot attach a tool that is not in your groups.');
                }
            }
        }

        $existing = $assistant->tools()->pluck('assistant_tool.requires_approval', 'tools.id');
        $explicit = $approvalIds === null ? null : array_map('intval', $approvalIds);
        $payload = [];
        foreach ($toolIds as $id) {
            $id = (int) $id;
            if ($explicit === null) {
                $payload[$id] = ['requires_approval' => $existing[$id] ?? null];
            } else {
                $payload[$id] = ['requires_approval' => in_array($id, $explicit, true)];
            }
        }
        $assistant->tools()->sync($payload);
        $this->republishMcpServers($user, $assistant);
    }

    private function republishMcpServers($user, Assistant $assistant): void
    {
        if (! $user) {
            return;
        }
        $servers = McpServer::query()
            ->whereHas('assistants', fn ($query) => $query->where('assistants.id', $assistant->id))
            ->get();
        $service = app(McpServerService::class);
        foreach ($servers as $server) {
            if (CatalogAccess::mayManageMcpServer($user, $server)) {
                $service->rebuildPublishedTools($server);
            }
        }
    }
}
