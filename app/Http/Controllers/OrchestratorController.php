<?php

namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Orchestrator;
use App\Services\OrchestratorService;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OrchestratorController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $service = app(OrchestratorService::class);
        $rows = Orchestrator::query()
            ->where('is_active', true)
            ->with(['primaryAssistant:id,name', 'assistants'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (Orchestrator $row) => $this->presentPublic($row, $request->user(), true, $service));

        return response()->json(['orchestrators' => $rows]);
    }

    public function show(Request $request, Orchestrator $orchestrator, OrchestratorService $service): JsonResponse
    {
        if (! $orchestrator->is_active) {
            abort(404);
        }
        $orchestrator->load(['primaryAssistant:id,name', 'assistants']);

        return response()->json($this->presentPublic($orchestrator, $request->user(), true, $service));
    }

    public function start(Request $request, Orchestrator $orchestrator): JsonResponse
    {
        $user = $request->user();
        if (! $orchestrator->is_active || ! $orchestrator->primary_assistant_id) {
            return response()->json(['success' => false, 'error' => 'Orchestrator unavailable.'], 422);
        }
        $assistant = $orchestrator->primaryAssistant;
        if (! $assistant || ! CatalogAccess::mayUseAssistant($user, $assistant)) {
            abort(403, 'You cannot start this orchestrator.');
        }

        $conversation = Conversation::create([
            'title' => $orchestrator->name,
            'assistant_id' => $assistant->id,
            'orchestrator_id' => $orchestrator->id,
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'model_id' => $assistant->model_id,
            'system_message' => $assistant->system_message,
        ]);
        if ($assistant->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }

        $service = app(OrchestratorService::class);
        $orchestrator->loadMissing(['primaryAssistant:id,name', 'assistants']);

        return response()->json([
            'success' => true,
            'conversation_id' => $conversation->id,
            'conversation' => $conversation->fresh(['assistant']),
            'orchestrator' => $this->presentPublic($orchestrator, $user, true, $service),
            'assistant' => [
                'id' => $assistant->id,
                'name' => $assistant->name,
            ],
            'message' => 'Orchestrator conversation started.',
        ]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $rows = Orchestrator::query();
        if (! $this->seesAll($request)) {
            $rows->where('user_id', $request->user()->id);
        }
        $rows = $rows
            ->with(['primaryAssistant:id,name', 'assistants:id,name'])
            ->withCount('assistants')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (Orchestrator $row) => $this->presentAdmin($row, false));

        return response()->json(['orchestrators' => $rows]);
    }

    public function adminShow(Request $request, Orchestrator $orchestrator): JsonResponse
    {
        $this->assertOwn($request, $orchestrator);
        $orchestrator->load(['primaryAssistant:id,name', 'assistants' => function ($q) {
            $q->orderByPivot('sort_order');
        }]);

        return response()->json($this->presentAdmin($orchestrator, true));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255|unique:orchestrators,slug',
            'description' => 'nullable|string|max:2000',
            'primary_assistant_id' => 'nullable|integer|exists:assistants,id',
            'is_default' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $slug = $data['slug'] ?? Str::slug($data['name']);
        if ($slug === '' || Orchestrator::query()->where('slug', $slug)->exists()) {
            $slug = Str::slug($data['name']).'-'.Str::lower(Str::random(4));
        }

        if (! empty($data['is_default']) && $this->seesAll($request)) {
            Orchestrator::query()->where('is_default', true)->update(['is_default' => false]);
        }

        $row = Orchestrator::create([
            'name' => $data['name'],
            'slug' => $slug,
            'description' => $data['description'] ?? null,
            'primary_assistant_id' => $data['primary_assistant_id'] ?? null,
            'user_id' => $request->user()->id,
            'is_default' => $this->seesAll($request) && (bool) ($data['is_default'] ?? false),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        $row->load(['primaryAssistant:id,name'])->loadCount('assistants');

        return response()->json([
            'message' => 'Orchestrator created.',
            'orchestrator' => $this->presentAdmin($row, false),
        ], 201);
    }

    public function update(Request $request, Orchestrator $orchestrator): JsonResponse
    {
        $this->assertOwn($request, $orchestrator);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'slug' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('orchestrators', 'slug')->ignore($orchestrator->id)],
            'description' => 'nullable|string|max:2000',
            'primary_assistant_id' => 'nullable|integer|exists:assistants,id',
            'is_default' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        if (! $this->seesAll($request)) {
            unset($data['is_default']);
        }
        if (! empty($data['is_default'])) {
            Orchestrator::query()->where('is_default', true)->where('id', '!=', $orchestrator->id)->update(['is_default' => false]);
        }

        $orchestrator->fill($data);
        $orchestrator->save();
        $orchestrator->load(['primaryAssistant:id,name', 'assistants'])->loadCount('assistants');

        return response()->json([
            'message' => 'Orchestrator updated.',
            'orchestrator' => $this->presentAdmin($orchestrator, true),
        ]);
    }

    public function destroy(Request $request, Orchestrator $orchestrator): JsonResponse
    {
        $this->assertOwn($request, $orchestrator);
        $orchestrator->delete();

        return response()->json(['message' => 'Orchestrator deleted.']);
    }

    public function syncAssistants(Request $request, Orchestrator $orchestrator): JsonResponse
    {
        $this->assertOwn($request, $orchestrator);
        $data = $request->validate([
            'assistants' => 'present|array',
            'assistants.*.assistant_id' => 'required|integer|exists:assistants,id',
            'assistants.*.label' => 'nullable|string|max:255',
            'assistants.*.handles' => 'nullable|string|max:2000',
            'assistants.*.default_path' => 'nullable|string|max:255',
            'assistants.*.sort_order' => 'nullable|integer|min:0',
            'assistants.*.is_active' => 'sometimes|boolean',
        ]);

        $sync = [];
        foreach ($data['assistants'] as $index => $item) {
            $id = (int) $item['assistant_id'];
            if (! $this->seesAll($request)) {
                $assistant = Assistant::query()->find($id);
                if (! $assistant || ! CatalogAccess::mayUseAssistant($request->user(), $assistant)) {
                    abort(403, 'You can only add your own assistants.');
                }
            }
            $sync[$id] = [
                'label' => $item['label'] ?? null,
                'handles' => $item['handles'] ?? null,
                'default_path' => $item['default_path'] ?? null,
                'sort_order' => (int) ($item['sort_order'] ?? $index),
                'is_active' => array_key_exists('is_active', $item) ? (bool) $item['is_active'] : true,
            ];
        }
        $orchestrator->assistants()->sync($sync);
        $orchestrator->load(['primaryAssistant:id,name', 'assistants' => function ($q) {
            $q->orderByPivot('sort_order');
        }])->loadCount('assistants');

        return response()->json([
            'message' => 'Roster updated.',
            'orchestrator' => $this->presentAdmin($orchestrator, true),
        ]);
    }

    private function presentPublic(Orchestrator $row, $user, bool $withDepartments, ?OrchestratorService $service = null): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'slug' => $row->slug,
            'description' => $row->description,
            'is_default' => $row->is_default,
            'primary_assistant' => $row->primaryAssistant ? [
                'id' => $row->primaryAssistant->id,
                'name' => $row->primaryAssistant->name,
            ] : null,
            'can_attach' => $user ? CatalogAccess::mayAttachOrchestrator($user, $row) : false,
        ];
        if ($withDepartments && $service && $user) {
            $data['departments'] = $service->departmentsFor($row, $user)->all();
        }

        return $data;
    }

    private function presentAdmin(Orchestrator $row, bool $withRoster): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'slug' => $row->slug,
            'description' => $row->description,
            'is_default' => (bool) $row->is_default,
            'is_active' => (bool) $row->is_active,
            'primary_assistant_id' => $row->primary_assistant_id,
            'primary_assistant' => $row->primaryAssistant ? [
                'id' => $row->primaryAssistant->id,
                'name' => $row->primaryAssistant->name,
            ] : null,
            'assistants_count' => $row->assistants_count ?? $row->assistants->count(),
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
        if ($withRoster) {
            $data['assistants'] = $row->assistants->map(function (Assistant $assistant) {
                return [
                    'id' => $assistant->id,
                    'name' => $assistant->name,
                    'label' => $assistant->pivot->label,
                    'handles' => $assistant->pivot->handles,
                    'default_path' => $assistant->pivot->default_path,
                    'sort_order' => (int) $assistant->pivot->sort_order,
                    'is_active' => (bool) $assistant->pivot->is_active,
                ];
            })->values()->all();
        }

        return $data;
    }

    private function seesAll(Request $request): bool
    {
        $user = $request->user();

        return $user && ((method_exists($user, 'isAdmin') && $user->isAdmin()) || CatalogAccess::isCatalogAdmin($user));
    }

    private function assertOwn(Request $request, Orchestrator $orchestrator): void
    {
        if ($this->seesAll($request)) {
            return;
        }
        if ((int) $orchestrator->user_id !== (int) $request->user()?->id) {
            abort(403, 'You can only change your own orchestrator.');
        }
    }
}
