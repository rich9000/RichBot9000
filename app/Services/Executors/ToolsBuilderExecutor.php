<?php

namespace App\Services\Executors;

use App\Models\Tool;
use App\Services\Tools\CatalogAccess;

class ToolsBuilderExecutor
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

    public function tool_list($arguments)
    {
        $user = $this->user;
        if (! $user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = CatalogAccess::isCatalogAdmin($user)
            ? Tool::query()->with(['groups', 'parameters'])
            : CatalogAccess::accessibleTools($user);
        $needle = trim((string) ($arguments['query'] ?? $arguments['name'] ?? ''));
        if ($needle !== '') {
            $query->where(function ($q) use ($needle) {
                $q->where('name', 'like', '%'.$needle.'%')
                    ->orWhere('description', 'like', '%'.$needle.'%');
            });
        }
        [$limit, $offset] = $this->pageWindow($arguments, 80, 100);
        $total = (clone $query)->toBase()->getCountForPagination();
        $rows = $query->orderBy('name')->offset($offset)->limit($limit)->get()->map(fn (Tool $tool) => $this->present($tool, false));

        return [
            'success' => true,
            'data' => $rows,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    public function tool_get($arguments)
    {
        $id = $arguments['tool_id'] ?? null;
        $name = $arguments['name'] ?? null;
        $user = $this->user;
        if (! $user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = CatalogAccess::isCatalogAdmin($user)
            ? Tool::query()->with(['parameters', 'groups', 'assistants:id,name'])
            : CatalogAccess::accessibleTools($user)->with('assistants:id,name');
        $tool = null;
        if ($id) {
            $tool = (clone $query)->find($id);
        } elseif ($name) {
            $tool = (clone $query)->where('name', $name)->first();
        }
        if (! $tool) {
            return ['success' => false, 'error' => 'Tool not found'];
        }

        return ['success' => true, 'data' => $this->present($tool, true)];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'tool_list',
                'description' => 'List tools this user can use',
                'strict' => true,
                'parameters' => [
                    ['name' => 'query', 'type' => 'string', 'required' => false, 'description' => 'Optional search by name or description'],
                    ['name' => 'limit', 'type' => 'integer', 'required' => false, 'description' => 'Page size, default 80, max 100'],
                    ['name' => 'offset', 'type' => 'integer', 'required' => false, 'description' => 'Rows to skip'],
                    ['name' => 'page', 'type' => 'integer', 'required' => false, 'description' => '1-based page. Used when offset is omitted'],
                ],
            ],
            [
                'name' => 'tool_get',
                'description' => 'Get one tool, including parameters and which assistants have it',
                'strict' => true,
                'parameters' => [
                    ['name' => 'tool_id', 'type' => 'integer', 'required' => false, 'description' => 'Tool id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Tool name'],
                ],
            ],
            [
                'name' => 'tool_create',
                'description' => 'Create a catalog tool. Catalog admin only. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Tool method name, snake_case'],
                    ['name' => 'description', 'type' => 'string', 'required' => true, 'description' => 'What the tool does'],
                    ['name' => 'param_name', 'type' => 'string', 'required' => false, 'description' => 'Optional first parameter name'],
                    ['name' => 'param_type', 'type' => 'string', 'required' => false, 'description' => 'string, integer, boolean'],
                    ['name' => 'param_description', 'type' => 'string', 'required' => false, 'description' => 'Parameter description'],
                ],
            ],
        ];
    }

    public function tool_create($arguments)
    {
        $user = $this->user;
        if (! $user || ! CatalogAccess::isCatalogAdmin($user)) {
            return ['success' => false, 'error' => 'Catalog admin required'];
        }
        $name = trim((string) ($arguments['name'] ?? ''));
        $description = trim((string) ($arguments['description'] ?? ''));
        if ($name === '' || $description === '') {
            return ['success' => false, 'error' => 'name and description are required'];
        }
        $tool = Tool::create([
            'name' => $name,
            'description' => $description,
            'strict' => true,
            'source' => 'native',
        ]);
        $paramName = trim((string) ($arguments['param_name'] ?? ''));
        if ($paramName !== '') {
            $tool->parameters()->create([
                'name' => $paramName,
                'type' => $arguments['param_type'] ?? 'string',
                'description' => $arguments['param_description'] ?? '',
                'required' => true,
            ]);
        }

        return ['success' => true, 'data' => $this->present($tool->fresh(['parameters', 'groups']), true)];
    }

    private function present(Tool $tool, bool $full): array
    {
        $row = [
            'id' => $tool->id,
            'name' => $tool->name,
            'description' => $tool->description,
            'source' => $tool->source ?: 'native',
            'groups' => $tool->groups?->pluck('name')->values()->all() ?? [],
        ];
        if ($full) {
            $row['parameters'] = $tool->parameterRows()->map(fn ($param) => [
                'name' => $param->name,
                'type' => $param->type,
                'required' => (bool) $param->required,
                'description' => $param->description,
            ])->values()->all();
            $row['assistants'] = $tool->assistants?->map(fn ($assistant) => [
                'id' => $assistant->id,
                'name' => $assistant->name,
            ])->values()->all() ?? [];
        }

        return $row;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function pageWindow(array $arguments, int $default, int $max): array
    {
        $limit = (int) ($arguments['limit'] ?? $arguments['per_page'] ?? $default);
        if ($limit < 1) {
            $limit = $default;
        }
        $limit = min($max, $limit);
        $offset = array_key_exists('offset', $arguments) ? (int) $arguments['offset'] : null;
        if ($offset === null && isset($arguments['page'])) {
            $offset = (max(1, (int) $arguments['page']) - 1) * $limit;
        }
        $offset = max(0, (int) $offset);

        return [$limit, $offset];
    }
}
