<?php

namespace App\Http\Controllers;

use App\Models\AiPlaybook;
use App\Services\AiJobService;
use App\Services\PlaybookAsSkill;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PlaybookController extends Controller
{
    public function adminIndex(Request $request): JsonResponse
    {
        if ($this->seesAll($request)) {
            app(AiJobService::class)->seedDefaults();
        }
        $rows = AiPlaybook::query()->withCount('steps')->orderBy('name');
        if (! $this->seesAll($request)) {
            $rows->where('user_id', $request->user()->id)->where('is_system', false);
        }
        $rows = $rows->get()
            ->map(fn (AiPlaybook $row) => $this->present($row, false));

        return response()->json(['playbooks' => $rows]);
    }

    public function adminShow(Request $request, AiPlaybook $playbook): JsonResponse
    {
        $this->assertOwn($request, $playbook);
        $playbook->load(['steps.assistant:id,name']);

        return response()->json($this->present($playbook, true));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255|unique:ai_playbooks,slug',
            'description' => 'nullable|string|max:4000',
            'match_hints' => 'nullable',
            'slot_schema' => 'nullable',
            'is_active' => 'sometimes|boolean',
        ]);
        $slug = $data['slug'] ?? Str::slug($data['name']);
        if ($slug === '' || AiPlaybook::query()->where('slug', $slug)->exists()) {
            $slug = Str::slug($data['name']).'-'.Str::lower(Str::random(4));
        }
        $row = AiPlaybook::create([
            'name' => $data['name'],
            'slug' => $slug,
            'description' => $data['description'] ?? null,
            'match_hints' => $this->list($data['match_hints'] ?? []),
            'slot_schema' => $this->json($data['slot_schema'] ?? null),
            'is_system' => false,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'user_id' => $request->user()->id,
        ]);

        return response()->json([
            'message' => 'Playbook created.',
            'playbook' => $this->present($row->fresh('steps'), true),
        ], 201);
    }

    public function update(Request $request, AiPlaybook $playbook): JsonResponse
    {
        $this->assertOwn($request, $playbook);
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'slug' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('ai_playbooks', 'slug')->ignore($playbook->id)],
            'description' => 'nullable|string|max:4000',
            'match_hints' => 'nullable',
            'slot_schema' => 'nullable',
            'is_active' => 'sometimes|boolean',
            'publish_as_skill' => 'sometimes|boolean',
            'enforce_tools' => 'sometimes|boolean',
            'grant_tools' => 'sometimes|boolean',
        ]);
        if (array_key_exists('match_hints', $data)) {
            $data['match_hints'] = $this->list($data['match_hints']);
        }
        if (array_key_exists('slot_schema', $data)) {
            $data['slot_schema'] = $this->json($data['slot_schema']);
        }
        $playbook->fill($data);
        $playbook->save();
        app(PlaybookAsSkill::class)->sync($playbook);

        return response()->json([
            'message' => 'Playbook updated.',
            'playbook' => $this->present($playbook->fresh(['steps.assistant:id,name']), true),
        ]);
    }

    public function destroy(Request $request, AiPlaybook $playbook): JsonResponse
    {
        $this->assertOwn($request, $playbook);
        if ($playbook->is_system) {
            return response()->json(['message' => 'System playbooks cannot be deleted.'], 422);
        }
        $playbook->delete();

        return response()->json(['message' => 'Playbook deleted.']);
    }

    public function syncSteps(Request $request, AiPlaybook $playbook): JsonResponse
    {
        $this->assertOwn($request, $playbook);
        $data = $request->validate([
            'steps' => 'present|array',
            'steps.*.label' => 'required|string|max:255',
            'steps.*.assistant_id' => 'nullable|integer|exists:assistants,id',
            'steps.*.brief' => 'nullable|string|max:4000',
            'steps.*.suggested_tools' => 'nullable',
            'steps.*.position' => 'nullable|integer|min:0',
            'steps.*.kind' => 'nullable|string|in:do,wave,gate,join',
            'steps.*.wave' => 'nullable|integer|min:0',
            'steps.*.on_fail' => 'nullable|string|in:stop,continue',
        ]);
        $playbook->steps()->delete();
        $previousWave = null;
        foreach (array_values($data['steps']) as $index => $item) {
            $meta = app(AiJobService::class)->stepMeta($item, $index, $previousWave);
            $playbook->steps()->create([
                'position' => (int) ($item['position'] ?? $index),
                'kind' => $meta['kind'],
                'wave' => $meta['wave'],
                'label' => $item['label'],
                'assistant_id' => $item['assistant_id'] ?? null,
                'brief' => $item['brief'] ?? null,
                'suggested_tools' => $this->list($item['suggested_tools'] ?? []),
                'on_fail' => $meta['on_fail'],
            ]);
            $previousWave = $meta['wave'];
        }
        app(PlaybookAsSkill::class)->sync($playbook);

        return response()->json([
            'message' => 'Steps updated.',
            'playbook' => $this->present($playbook->fresh(['steps.assistant:id,name']), true),
        ]);
    }

    public function cancelJob(Request $request, $id, $job): JsonResponse
    {
        $conversation = \App\Models\Conversation::findOrFail($id);
        $this->authorize('update', $conversation);
        $row = \App\Models\AiJob::query()->where('conversation_id', $conversation->id)->findOrFail($job);

        return response()->json(app(AiJobService::class)->cancel($conversation, $request->user()));
    }

    private function present(AiPlaybook $row, bool $full): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'slug' => $row->slug,
            'description' => $row->description,
            'is_system' => (bool) $row->is_system,
            'is_active' => (bool) $row->is_active,
            'publish_as_skill' => (bool) $row->publish_as_skill,
            'enforce_tools' => (bool) $row->enforce_tools,
            'grant_tools' => (bool) $row->grant_tools,
            'skill_id' => $row->skill_id,
            'steps_count' => $row->steps_count ?? $row->steps->count(),
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
        if ($full) {
            $data['match_hints'] = $row->match_hints ?: [];
            $data['slot_schema'] = $row->slot_schema;
            $data['steps'] = $row->steps->map(fn ($step) => [
                'id' => $step->id,
                'position' => $step->position,
                'kind' => $step->kind ?: 'do',
                'wave' => (int) $step->wave,
                'on_fail' => $step->on_fail ?: 'stop',
                'label' => $step->label,
                'assistant_id' => $step->assistant_id,
                'assistant_name' => $step->assistant?->name,
                'brief' => $step->brief,
                'suggested_tools' => $step->suggested_tools ?: [],
            ])->values()->all();
        }

        return $data;
    }

    private function list($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(function ($item) {
                return is_string($item) ? trim($item) : $item;
            }, $value), fn ($item) => $item !== '' && $item !== null));
        }
        if (! is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    private function json($value)
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private function seesAll(Request $request): bool
    {
        $user = $request->user();

        return $user && ((method_exists($user, 'isAdmin') && $user->isAdmin()) || CatalogAccess::isCatalogAdmin($user));
    }

    private function assertOwn(Request $request, AiPlaybook $playbook): void
    {
        if ($this->seesAll($request)) {
            return;
        }
        if ((int) $playbook->user_id !== (int) $request->user()?->id || $playbook->is_system) {
            abort(403, 'You can only change your own playbook.');
        }
    }
}
