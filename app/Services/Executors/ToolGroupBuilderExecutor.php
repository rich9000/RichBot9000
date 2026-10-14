<?php

namespace App\Services\Executors;

use App\Models\Tool;
use App\Models\ToolGroup;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Facades\Validator;

class ToolGroupBuilderExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function tool_group_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->ownedQuery()->withCount('tools')->orderBy('name')->get()
            ->map(fn (ToolGroup $row) => $this->present($row, false));

        return ['success' => true, 'data' => $rows];
    }

    public function tool_group_get($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $row = $this->ownedQuery()->with(['tools:id,name'])->find($arguments['tool_group_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Tool group not found'];
        }

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function tool_group_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $row = ToolGroup::create([
                'user_id' => $this->user->id,
                'name' => $arguments['name'],
                'description' => $arguments['description'] ?? null,
                'type' => $this->admin() ? ToolGroup::TYPE_TEAM : ToolGroup::TYPE_PERSONAL,
            ]);
            $ids = $this->toolIds($arguments['tool_ids'] ?? $arguments['tool_names'] ?? null);
            if ($ids) {
                $row->tools()->sync($ids);
            }

            return ['success' => true, 'data' => $this->present($row->fresh(['tools']), true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function tool_group_update($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $row = $this->ownedQuery()->find($arguments['tool_group_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Tool group not found'];
        }
        $payload = [];
        foreach (['name', 'description'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if ($payload) {
            $row->update($payload);
        }
        if (array_key_exists('tool_ids', $arguments) || array_key_exists('tool_names', $arguments)) {
            $row->tools()->sync($this->toolIds($arguments['tool_ids'] ?? $arguments['tool_names'] ?? []));
        }

        return ['success' => true, 'data' => $this->present($row->fresh(['tools']), true)];
    }

    public function tool_group_delete($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $row = $this->ownedQuery()->find($arguments['tool_group_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Tool group not found'];
        }
        $id = $row->id;
        $row->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'tool_group_list',
                'description' => 'List catalog tool groups',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'tool_group_get',
                'description' => 'Get one tool group and its tools',
                'strict' => true,
                'parameters' => [
                    ['name' => 'tool_group_id', 'type' => 'integer', 'required' => true, 'description' => 'Tool group id'],
                ],
            ],
            [
                'name' => 'tool_group_create',
                'description' => 'Create a tool group. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Group name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Description'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated tool names to attach'],
                ],
            ],
            [
                'name' => 'tool_group_update',
                'description' => 'Update a tool group',
                'strict' => true,
                'parameters' => [
                    ['name' => 'tool_group_id', 'type' => 'integer', 'required' => true, 'description' => 'Tool group id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Group name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Description'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated tool names to attach'],
                ],
            ],
            [
                'name' => 'tool_group_delete',
                'description' => 'Delete a tool group',
                'strict' => true,
                'parameters' => [
                    ['name' => 'tool_group_id', 'type' => 'integer', 'required' => true, 'description' => 'Tool group id'],
                ],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && CatalogAccess::isCatalogAdmin($this->user);
    }

    private function ownedQuery()
    {
        $query = ToolGroup::query();
        if (! $this->admin()) {
            $query->where('user_id', $this->user?->id ?: 0);
        }

        return $query;
    }

    private function toolIds($value): array
    {
        if (is_array($value)) {
            $names = $value;
        } else {
            $names = array_filter(array_map('trim', explode(',', (string) $value)));
        }
        if (! $names) {
            return [];
        }
        $ids = [];
        foreach ($names as $name) {
            if (is_numeric($name)) {
                $id = (int) $name;
                if ($this->admin() || CatalogAccess::mayAttachTool($this->user, $id)) {
                    $ids[] = $id;
                }
                continue;
            }
            $id = Tool::query()->where('name', $name)->value('id');
            if ($id && ($this->admin() || CatalogAccess::mayAttachTool($this->user, (int) $id))) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function present(ToolGroup $row, bool $full): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'description' => $row->description,
            'tool_count' => $row->tools_count ?? $row->tools->count(),
        ];
        if ($full) {
            $data['tools'] = $row->tools->map(fn (Tool $tool) => [
                'id' => $tool->id,
                'name' => $tool->name,
            ])->values()->all();
        }

        return $data;
    }
}
