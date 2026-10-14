<?php

namespace App\Services\Executors;

use App\Models\AiModel;
use App\Models\Assistant;
use App\Models\McpServer;
use App\Models\Tool;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpServerService;
use Exception;
use Illuminate\Support\Facades\Validator;

class AssistantBuilderExecutor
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

    public function assistant_list($arguments)
    {
        $user = $this->user;
        if (! $user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = CatalogAccess::usableAssistantsQuery($user)->with('aiModel')->get()->unique('id')->values()->map(function (Assistant $row) use ($user) {
            return [
                'id' => $row->id,
                'name' => $row->name,
                'owned' => (int) $row->user_id === (int) $user->id,
                'readonly' => CatalogAccess::isReadonlyAssistant($user, $row),
                'model' => $this->modelName($row),
                'tool_count' => $row->tools?->count() ?? 0,
            ];
        });

        return ['success' => true, 'data' => $rows];
    }

    public function assistant_get($arguments)
    {
        $id = $arguments['assistant_id'] ?? null;
        if (! $id) {
            return ['success' => false, 'error' => 'assistant_id is required'];
        }
        $assistant = Assistant::with(['tools:id,name,description', 'aiModel:id,name'])->find($id);
        if (! $assistant || ! CatalogAccess::mayUseAssistant($this->user, $assistant)) {
            return ['success' => false, 'error' => 'Assistant not found'];
        }

        return ['success' => true, 'data' => $this->present($assistant)];
    }

    public function assistant_create($arguments)
    {
        $user = $this->user;
        if (! $user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'system_message' => 'required|string',
            'model_id' => 'nullable',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $modelId = $arguments['model_id']
                ?? AiModel::query()->where('name', 'like', 'gpt-%')->orderBy('id')->value('id')
                ?? Assistant::query()->whereNotNull('model_id')->value('model_id');
            $assistant = Assistant::create([
                'name' => $arguments['name'],
                'system_message' => $arguments['system_message'],
                'user_id' => $user->id,
                'model_id' => $modelId,
                'type' => 'assistant',
                'interactive' => true,
                'is_public' => false,
            ]);
            $toolIds = $this->parseIds($arguments['tool_ids'] ?? []);
            $toolNames = $this->parseNames($arguments['tool_names'] ?? []);
            if ($toolIds || $toolNames) {
                $this->syncTools($user, $assistant, $toolIds, $toolNames);
            }

            return ['success' => true, 'data' => $this->present($assistant->fresh(['tools', 'model']))];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function assistant_update($arguments)
    {
        $id = $arguments['assistant_id'] ?? null;
        if (! $id) {
            return ['success' => false, 'error' => 'assistant_id is required'];
        }
        $assistant = Assistant::find($id);
        if (! $assistant) {
            return ['success' => false, 'error' => 'Assistant not found'];
        }
        if (CatalogAccess::isReadonlyAssistant($this->user, $assistant) && ! CatalogAccess::isCatalogAdmin($this->user)) {
            return ['success' => false, 'error' => 'You can only edit assistants you own.'];
        }
        $payload = [];
        foreach (['name', 'system_message', 'model_id', 'type'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (array_key_exists('interactive', $arguments)) {
            $payload['interactive'] = (bool) $arguments['interactive'];
        }
        if ($payload) {
            $assistant->update($payload);
        }
        if (array_key_exists('tool_ids', $arguments) || array_key_exists('tool_names', $arguments)) {
            $this->syncTools(
                $this->user,
                $assistant,
                $this->parseIds($arguments['tool_ids'] ?? []),
                $this->parseNames($arguments['tool_names'] ?? [])
            );
        }

        return ['success' => true, 'data' => $this->present($assistant->fresh(['tools', 'model']))];
    }

    public function assistant_delete($arguments)
    {
        $id = $arguments['assistant_id'] ?? null;
        $assistant = Assistant::find($id);
        if (! $assistant) {
            return ['success' => false, 'error' => 'Assistant not found'];
        }
        if (CatalogAccess::isReadonlyAssistant($this->user, $assistant) && ! CatalogAccess::isCatalogAdmin($this->user)) {
            return ['success' => false, 'error' => 'You can only delete assistants you own.'];
        }
        $assistant->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function assistant_tools_set($arguments)
    {
        $arguments['tool_ids'] = $arguments['tool_ids'] ?? [];

        return $this->assistant_update($arguments);
    }

    private function syncTools($user, Assistant $assistant, array $toolIds, array $toolNames = []): void
    {
        $ids = [];
        foreach ($toolIds as $id) {
            $id = (int) $id;
            if ($id && CatalogAccess::mayAttachTool($user, $id)) {
                $ids[] = $id;
            }
        }
        if ($toolNames) {
            $found = Tool::query()->whereIn('name', $toolNames)->pluck('id')->all();
            foreach ($found as $id) {
                if (CatalogAccess::mayAttachTool($user, (int) $id)) {
                    $ids[] = (int) $id;
                }
            }
        }
        $existing = $assistant->tools()->pluck('assistant_tool.requires_approval', 'tools.id');
        $payload = [];
        foreach (array_unique($ids) as $id) {
            $payload[$id] = ['requires_approval' => $existing[$id] ?? null];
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

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'assistant_list',
                'description' => 'List assistants this user can use',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'assistant_get',
                'description' => 'Get one assistant, including prompt and tools',
                'strict' => true,
                'parameters' => [
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => true, 'description' => 'Assistant id'],
                ],
            ],
            [
                'name' => 'assistant_create',
                'description' => 'Create a private assistant for this user. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Assistant name'],
                    ['name' => 'system_message', 'type' => 'string', 'required' => true, 'description' => 'System prompt'],
                    ['name' => 'model_id', 'type' => 'integer', 'required' => false, 'description' => 'Model id'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated tool names to attach'],
                    ['name' => 'tool_ids', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated tool ids to attach'],
                ],
            ],
            [
                'name' => 'assistant_update',
                'description' => 'Update an assistant this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => true, 'description' => 'Assistant id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Assistant name'],
                    ['name' => 'system_message', 'type' => 'string', 'required' => false, 'description' => 'System prompt'],
                    ['name' => 'model_id', 'type' => 'integer', 'required' => false, 'description' => 'Model id'],
                    ['name' => 'interactive', 'type' => 'boolean', 'required' => false, 'description' => 'Whether the assistant is interactive'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Replace attached tools with these names'],
                    ['name' => 'tool_ids', 'type' => 'string', 'required' => false, 'description' => 'Replace attached tools with these ids'],
                ],
            ],
            [
                'name' => 'assistant_delete',
                'description' => 'Delete an assistant this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => true, 'description' => 'Assistant id'],
                ],
            ],
            [
                'name' => 'assistant_tools_set',
                'description' => 'Replace the tools on an assistant this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => true, 'description' => 'Assistant id'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated tool names'],
                    ['name' => 'tool_ids', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated tool ids'],
                ],
            ],
        ];
    }

    private function parseIds($value): array
    {
        return array_values(array_filter(array_map('intval', $this->parseList($value))));
    }

    private function parseNames($value): array
    {
        return array_values(array_filter($this->parseList($value), fn ($name) => is_string($name) && $name !== '' && ! is_numeric($name)));
    }

    private function parseList($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter($value, fn ($item) => $item !== '' && $item !== null));
        }
        if (! is_string($value) || trim($value) === '') {
            return [];
        }
        $trim = trim($value);
        if (str_starts_with($trim, '[')) {
            $decoded = json_decode($trim, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return preg_split('/[,\s]+/', $trim, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * assistants.model is a string column and shadows the model() relation.
     */
    private function modelName(Assistant $assistant): ?string
    {
        $related = $assistant->aiModel;
        if ($related) {
            return $related->name;
        }
        $raw = $assistant->getAttributes()['model'] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    private function present(Assistant $assistant): array
    {
        return [
            'id' => $assistant->id,
            'name' => $assistant->name,
            'system_message' => $assistant->system_message,
            'model_id' => $assistant->model_id,
            'model' => $this->modelName($assistant),
            'interactive' => (bool) $assistant->interactive,
            'tools' => $assistant->tools->map(fn ($tool) => [
                'id' => $tool->id,
                'name' => $tool->name,
                'description' => $tool->description,
            ])->values()->all(),
        ];
    }
}
