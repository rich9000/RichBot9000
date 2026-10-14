<?php

namespace App\Services\Executors;

use App\Models\Assistant;
use App\Models\McpServer;
use App\Models\Tool;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpServerService;
use Exception;

class McpServerBuilderExecutor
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

    public function mcp_server_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }

        $rows = $this->ownedQuery()->orderBy('name')->get()->map(fn (McpServer $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function mcp_server_get($arguments)
    {
        $row = $this->find($arguments['mcp_server_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'MCP server not found'];
        }
        $row->load(['assistants:id,name', 'resources:id,mcp_server_id,name,kind']);

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function mcp_server_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name === '') {
            return ['success' => false, 'error' => 'name is required'];
        }
        try {
            $server = app(McpServerService::class)->create($this->user, array_merge([
                'name' => $name,
                'description' => $arguments['description'] ?? null,
                'orchestrator_id' => $arguments['orchestrator_id'] ?? null,
            ], $this->attachmentPayload($arguments)));

            return ['success' => true, 'data' => $this->present($server)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mcp_server_update($arguments)
    {
        $row = $this->find($arguments['mcp_server_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'MCP server not found'];
        }
        $payload = [];
        foreach (['name', 'description', 'status'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (array_key_exists('orchestrator_id', $arguments)) {
            $payload['orchestrator_id'] = $arguments['orchestrator_id'];
        }
        $payload = array_merge($payload, $this->attachmentPayload($arguments));
        try {
            $server = app(McpServerService::class)->update($this->user, $row, $payload);

            return ['success' => true, 'data' => $this->present($server)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mcp_server_add_resource($arguments)
    {
        $row = $this->find($arguments['mcp_server_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'MCP server not found'];
        }
        $kind = $arguments['kind'] ?? 'text';
        $payload = [
            'kind' => $kind,
            'name' => $arguments['name'] ?? 'Resource',
            'description' => $arguments['description'] ?? null,
            'body' => $arguments['body'] ?? null,
        ];
        if ($kind === 'dynamic') {
            $tool = Tool::query()->where('name', $arguments['tool_name'] ?? '')->first();
            if (! $tool || ! CatalogAccess::mayAttachTool($this->user, $tool->id)) {
                return ['success' => false, 'error' => 'tool_name must be a tool this account can use'];
            }
            $payload['tool_id'] = $tool->id;
        }
        if ($kind === 'document') {
            $payload['document_id'] = $arguments['document_id'] ?? null;
        }
        try {
            $resource = app(McpServerService::class)->addResource($this->user, $row, $payload);

            return ['success' => true, 'data' => [
                'id' => $resource->id,
                'name' => $resource->name,
                'kind' => $resource->kind,
                'uri' => $resource->publicUri(),
            ]];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function mcp_server_prompt_set($arguments)
    {
        $row = $this->find($arguments['mcp_server_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'MCP server not found'];
        }
        $assistantId = (int) ($arguments['assistant_id'] ?? 0);
        $assistant = $assistantId ? Assistant::find($assistantId) : null;
        if (! $assistant || ! CatalogAccess::mayUseAssistant($this->user, $assistant)) {
            return ['success' => false, 'error' => 'Assistant not found'];
        }
        if (CatalogAccess::isReadonlyAssistant($this->user, $assistant) && ! CatalogAccess::isCatalogAdmin($this->user)) {
            return ['success' => false, 'error' => 'You can only edit assistants you own.'];
        }

        try {
            $update = ['assistant_id' => $assistant->id];
            if (array_key_exists('system_message', $arguments) && $arguments['system_message'] !== '') {
                $update['system_message'] = $arguments['system_message'];
            }
            if (array_key_exists('tool_names', $arguments)) {
                $update['tool_names'] = $arguments['tool_names'];
            }
            $saved = (new AssistantBuilderExecutor($this->user))->assistant_update($update);
            if (empty($saved['success'])) {
                return $saved;
            }

            $attached = $row->assistants()->pluck('assistants.id')->map(fn ($id) => (int) $id)->all();
            if (! in_array($assistant->id, $attached, true)) {
                $attached[] = $assistant->id;
            }
            $service = app(McpServerService::class);
            $service->syncAttachments($this->user, $row, ['assistant_ids' => $attached]);

            foreach ($this->idList($arguments['document_ids'] ?? []) as $documentId) {
                $exists = $row->resources()->where('kind', 'document')->where('document_id', $documentId)->exists();
                if ($exists) {
                    continue;
                }
                $service->addResource($this->user, $row, [
                    'kind' => 'document',
                    'document_id' => $documentId,
                ]);
            }

            return ['success' => true, 'data' => $this->present($row->fresh(['assistants:id,name', 'resources:id,mcp_server_id,name,kind']), true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema(): array
    {
        return [
            [
                'name' => 'mcp_server_list',
                'description' => 'List MCP servers this account owns',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'mcp_server_get',
                'description' => 'Get one MCP server, its assistants, and its resources',
                'strict' => true,
                'parameters' => [
                    ['name' => 'mcp_server_id', 'type' => 'integer', 'required' => true, 'description' => 'MCP server id'],
                ],
            ],
            [
                'name' => 'mcp_server_create',
                'description' => 'Create an MCP server for this account. Mint the bearer on the MCP servers page. Do not paste the bearer into chat.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Server name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'What this connection is for'],
                    ['name' => 'orchestrator_id', 'type' => 'integer', 'required' => false, 'description' => 'Orchestrator whose assistants are published'],
                    ['name' => 'assistant_ids', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated assistant ids to publish. Their prompts and tools go on this server.'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated extra tool names to publish, in addition to assistant tools'],
                ],
            ],
            [
                'name' => 'mcp_server_update',
                'description' => 'Update an MCP server this account owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'mcp_server_id', 'type' => 'integer', 'required' => true, 'description' => 'MCP server id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Server name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Description'],
                    ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => 'active or disabled'],
                    ['name' => 'orchestrator_id', 'type' => 'integer', 'required' => false, 'description' => 'Orchestrator id'],
                    ['name' => 'assistant_ids', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated assistant ids to publish. Replaces the assistant list. Their prompts and tools stay on this server.'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated extra tool names to publish. Replaces the extra tool list.'],
                ],
            ],
            [
                'name' => 'mcp_server_add_resource',
                'description' => 'Add an instruction resource. kind text stores body. kind dynamic runs tool_name when the client reads it. kind document attaches a document_id.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'mcp_server_id', 'type' => 'integer', 'required' => true, 'description' => 'MCP server id'],
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Resource name'],
                    ['name' => 'kind', 'type' => 'string', 'required' => false, 'description' => 'text, dynamic, or document. Default text'],
                    ['name' => 'body', 'type' => 'string', 'required' => false, 'description' => 'Text body when kind is text'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Short description'],
                    ['name' => 'tool_name', 'type' => 'string', 'required' => false, 'description' => 'Tool to run when kind is dynamic. Use skill_search for the live skill index'],
                    ['name' => 'document_id', 'type' => 'integer', 'required' => false, 'description' => 'Document id when kind is document'],
                ],
            ],
            [
                'name' => 'mcp_server_prompt_set',
                'description' => 'Edit one assistant prompt on an MCP server this account owns. Sets the prompt text, attaches tool_names to that assistant, publishes the assistant on the server, and attaches document_ids as docs.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'mcp_server_id', 'type' => 'integer', 'required' => true, 'description' => 'MCP server id'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => true, 'description' => 'Assistant whose prompt is published on this server'],
                    ['name' => 'system_message', 'type' => 'string', 'required' => false, 'description' => 'Replacement prompt text'],
                    ['name' => 'tool_names', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated tool names to attach to this assistant. Replaces that assistant’s tools.'],
                    ['name' => 'document_ids', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated document ids to attach on this MCP server'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function attachmentPayload(array $arguments): array
    {
        $payload = [];
        if (array_key_exists('assistant_ids', $arguments) && $arguments['assistant_ids'] !== '' && $arguments['assistant_ids'] !== null) {
            $payload['assistant_ids'] = $this->idList($arguments['assistant_ids']);
        }
        if (array_key_exists('tool_names', $arguments) && trim((string) $arguments['tool_names']) !== '') {
            $payload['extra_tool_ids'] = $this->toolIdsFromNames($arguments['tool_names']);
        }

        return $payload;
    }

    /**
     * @return array<int, int>
     */
    private function idList(mixed $value): array
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/\s*,\s*/', trim((string) $value)) ?: [];
        }

        return collect($parts)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }

    /**
     * @return array<int, int>
     */
    private function toolIdsFromNames(mixed $value): array
    {
        $names = is_array($value) ? $value : (preg_split('/\s*,\s*/', trim((string) $value)) ?: []);
        $ids = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }
            $tool = Tool::query()->where('name', $name)->first();
            if (! $tool || ! CatalogAccess::mayAttachTool($this->user, $tool->id)) {
                throw new Exception('This account cannot attach tool '.$name.'.');
            }
            $ids[] = (int) $tool->id;
        }

        return array_values(array_unique($ids));
    }

    private function seesAll(): bool
    {
        return $this->user && CatalogAccess::isCatalogAdmin($this->user);
    }

    private function ownedQuery()
    {
        $query = McpServer::query();
        if (! $this->seesAll()) {
            $query->where('user_id', $this->user?->id ?: 0);
        }

        return $query;
    }

    private function find($id): ?McpServer
    {
        if (! $this->user || ! $id) {
            return null;
        }

        return $this->ownedQuery()->find($id);
    }

    private function present(McpServer $row, bool $full = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'slug' => $row->slug,
            'status' => $row->status,
            'url' => url('/mcp/'.$row->slug),
        ];
        if ($full) {
            $data['description'] = $row->description;
            $data['assistants'] = $row->relationLoaded('assistants')
                ? $row->assistants->map(fn ($assistant) => ['id' => $assistant->id, 'name' => $assistant->name])->values()->all()
                : [];
            $data['resources'] = $row->relationLoaded('resources')
                ? $row->resources->map(fn ($resource) => ['id' => $resource->id, 'name' => $resource->name, 'kind' => $resource->kind])->values()->all()
                : [];
        }

        return $data;
    }
}
