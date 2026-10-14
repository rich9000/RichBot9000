<?php

namespace App\Services\Executors;

use App\Models\AiPlaybook;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use Illuminate\Support\Str;

class PlaybookBuilderExecutor
{
    private $user;

    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setUser($user): void
    {
        $this->user = $user;
    }

    public function setConversation($conversation): void
    {
        $this->conversation = $conversation;
    }

    public function playbook_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->ownedQuery()->withCount('steps')->orderBy('name')->get()
            ->map(fn (AiPlaybook $row) => $this->present($row, false));

        return ['success' => true, 'data' => $rows];
    }

    public function playbook_get($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $id = $arguments['playbook_id'] ?? $arguments['id'] ?? null;
        $slug = $arguments['slug'] ?? $arguments['name'] ?? null;
        $query = $this->ownedQuery()->with(['steps.assistant:id,name']);
        if ($id) {
            $row = $query->find($id);
        } elseif ($slug) {
            $row = $query->where(function ($q) use ($slug) {
                $q->where('slug', $slug)->orWhere('name', $slug);
            })->first();
        } else {
            $row = null;
        }
        if (! $row) {
            return ['success' => false, 'error' => 'Playbook not found'];
        }

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function playbook_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name === '') {
            return ['success' => false, 'error' => 'name is required'];
        }
        $slug = Str::slug((string) ($arguments['slug'] ?? $name));
        if ($slug === '' || AiPlaybook::query()->where('slug', $slug)->exists()) {
            $slug = Str::slug($name).'-'.Str::lower(Str::random(4));
        }
        $row = AiPlaybook::create([
            'name' => $name,
            'slug' => $slug,
            'description' => $arguments['description'] ?? null,
            'match_hints' => $this->parseList($arguments['match_hints'] ?? []),
            'slot_schema' => $this->parseJson($arguments['slot_schema'] ?? null),
            'is_system' => false,
            'is_active' => array_key_exists('is_active', $arguments) ? $this->truthy($arguments['is_active']) : true,
            'enforce_tools' => array_key_exists('enforce_tools', $arguments) ? $this->truthy($arguments['enforce_tools']) : false,
            'grant_tools' => array_key_exists('grant_tools', $arguments) ? $this->truthy($arguments['grant_tools']) : false,
            'user_id' => $this->user?->id,
        ]);

        return ['success' => true, 'data' => $this->present($row->fresh('steps'), true)];
    }

    public function playbook_update($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $id = $arguments['playbook_id'] ?? $arguments['id'] ?? null;
        $row = $this->ownedQuery()->find($id);
        if (! $row) {
            return ['success' => false, 'error' => 'Playbook not found'];
        }
        $data = [];
        foreach (['name', 'description'] as $key) {
            if (array_key_exists($key, $arguments)) {
                $data[$key] = $arguments[$key];
            }
        }
        if (isset($arguments['slug'])) {
            $data['slug'] = Str::slug((string) $arguments['slug']);
        }
        if (array_key_exists('match_hints', $arguments)) {
            $data['match_hints'] = $this->parseList($arguments['match_hints']);
        }
        if (array_key_exists('slot_schema', $arguments)) {
            $data['slot_schema'] = $this->parseJson($arguments['slot_schema']);
        }
        if (array_key_exists('is_active', $arguments)) {
            $data['is_active'] = $this->truthy($arguments['is_active']);
        }
        foreach (['enforce_tools', 'grant_tools'] as $flag) {
            if (array_key_exists($flag, $arguments)) {
                $data[$flag] = $this->truthy($arguments[$flag]);
            }
        }
        $row->fill($data);
        $row->save();

        return ['success' => true, 'data' => $this->present($row->fresh(['steps.assistant:id,name']), true)];
    }

    public function playbook_steps_set($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $id = $arguments['playbook_id'] ?? $arguments['id'] ?? null;
        $row = $this->ownedQuery()->find($id);
        if (! $row) {
            return ['success' => false, 'error' => 'Playbook not found'];
        }
        $steps = $arguments['steps'] ?? [];
        if (is_string($steps)) {
            $decoded = json_decode($steps, true);
            $steps = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($steps)) {
            return ['success' => false, 'error' => 'steps must be an array'];
        }
        $row->steps()->delete();
        $previousWave = null;
        foreach (array_values($steps) as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            $meta = app(\App\Services\AiJobService::class)->stepMeta($item, $index, $previousWave);
            $row->steps()->create([
                'position' => (int) ($item['position'] ?? $index),
                'kind' => $meta['kind'],
                'wave' => $meta['wave'],
                'label' => $item['label'] ?? ('Step '.($index + 1)),
                'assistant_id' => $item['assistant_id'] ?? null,
                'brief' => $item['brief'] ?? null,
                'suggested_tools' => $this->parseList($item['suggested_tools'] ?? []),
                'on_fail' => $meta['on_fail'],
            ]);
            $previousWave = $meta['wave'];
        }

        return ['success' => true, 'data' => $this->present($row->fresh(['steps.assistant:id,name']), true)];
    }

    public function getMethodSchema(): array
    {
        return [
            [
                'name' => 'playbook_list',
                'description' => 'List AI job playbooks',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'playbook_get',
                'description' => 'Get one playbook including steps',
                'strict' => true,
                'parameters' => [
                    ['name' => 'playbook_id', 'type' => 'integer', 'required' => false],
                    ['name' => 'slug', 'type' => 'string', 'required' => false],
                ],
            ],
            [
                'name' => 'playbook_create',
                'description' => 'Create a playbook. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true],
                    ['name' => 'description', 'type' => 'string', 'required' => false],
                    ['name' => 'match_hints', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated keywords'],
                    ['name' => 'enforce_tools', 'type' => 'boolean', 'required' => false, 'description' => 'Do not start a step until its assistant has every named tool'],
                    ['name' => 'grant_tools', 'type' => 'boolean', 'required' => false, 'description' => 'For this run, attach named tools this account already has'],
                ],
            ],
            [
                'name' => 'playbook_update',
                'description' => 'Update a playbook',
                'strict' => true,
                'parameters' => [
                    ['name' => 'playbook_id', 'type' => 'integer', 'required' => true],
                    ['name' => 'name', 'type' => 'string', 'required' => false],
                    ['name' => 'description', 'type' => 'string', 'required' => false],
                    ['name' => 'match_hints', 'type' => 'string', 'required' => false],
                    ['name' => 'is_active', 'type' => 'boolean', 'required' => false],
                    ['name' => 'enforce_tools', 'type' => 'boolean', 'required' => false],
                    ['name' => 'grant_tools', 'type' => 'boolean', 'required' => false],
                ],
            ],
            [
                'name' => 'playbook_steps_set',
                'description' => 'Replace playbook steps',
                'strict' => true,
                'parameters' => [
                    ['name' => 'playbook_id', 'type' => 'integer', 'required' => true],
                    ['name' => 'steps', 'type' => 'string', 'required' => true, 'description' => 'JSON array of {label, assistant_id, brief, suggested_tools, kind (do|wave|gate|join), wave (int, same number = parallel group), on_fail (stop|continue)}'],
                ],
            ],
        ];
    }

    private function seesAll(): bool
    {
        return $this->user instanceof User && CatalogAccess::isCatalogAdmin($this->user);
    }

    private function ownedQuery()
    {
        $query = AiPlaybook::query();
        if (! $this->seesAll()) {
            $query->where('user_id', $this->user?->id ?: 0)->where('is_system', false);
        }

        return $query;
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
            'enforce_tools' => (bool) $row->enforce_tools,
            'grant_tools' => (bool) $row->grant_tools,
            'steps_count' => $row->steps_count ?? $row->steps->count(),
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

    private function parseList($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(fn ($item) => is_string($item) ? trim($item) : $item, $value)));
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

    private function parseJson($value)
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }
}
