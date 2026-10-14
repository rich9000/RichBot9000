<?php

namespace App\Services\Executors;

use App\Models\ConversationPath;
use App\Services\ConversationPathInboundService;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Facades\Validator;

class PathBuilderExecutor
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

    public function path_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $inbound = app(ConversationPathInboundService::class);
        $rows = $this->ownedQuery()->orderBy('name')->get()->map(function (ConversationPath $row) use ($inbound) {
            return $this->present($row, $inbound);
        });

        return ['success' => true, 'data' => $rows];
    }

    public function path_get($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $row = $this->ownedQuery()->find($arguments['path_id'] ?? $arguments['conversation_path_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Conversation path not found'];
        }

        return ['success' => true, 'data' => $this->present($row, app(ConversationPathInboundService::class), true)];
    }

    public function path_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'inbound_number' => 'nullable|string|max:32',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $row = ConversationPath::create([
                'user_id' => $this->user->id,
                'name' => $arguments['name'],
                'description' => $arguments['description'] ?? null,
                'nodes' => [[
                    'id' => 'entry-root',
                    'type' => 'entry',
                    'subtype' => 'root',
                    'content' => [],
                    'options' => [
                        'chat' => ['enabled' => false],
                        'twilioInbound' => [
                            'enabled' => ! empty($arguments['inbound_number']),
                            'phoneNumber' => $arguments['inbound_number'] ?? '',
                        ],
                        'twilioOutbound' => ['enabled' => false, 'phoneNumber' => '', 'initialMessage' => ''],
                    ],
                ]],
            ]);

            return ['success' => true, 'data' => $this->present($row, app(ConversationPathInboundService::class), true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function path_update($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $row = $this->ownedQuery()->find($arguments['path_id'] ?? $arguments['conversation_path_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Conversation path not found'];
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
        if (! empty($arguments['inbound_number'])) {
            app(ConversationPathInboundService::class)->setInboundNumber($row, $arguments['inbound_number']);
            $row = $row->fresh();
        }
        if (array_key_exists('nodes', $arguments) && $arguments['nodes'] !== null && $arguments['nodes'] !== '') {
            $nodes = $arguments['nodes'];
            if (is_string($nodes)) {
                $nodes = json_decode($nodes, true);
            }
            if (! is_array($nodes)) {
                return ['success' => false, 'error' => 'nodes must be a JSON array'];
            }
            $nodes = app(ConversationPathInboundService::class)->nodeList($nodes);
            $row->update(['nodes' => $nodes]);
            $row = $row->fresh();
        }

        return ['success' => true, 'data' => $this->present($row, app(ConversationPathInboundService::class), true)];
    }

    public function path_delete($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $row = $this->ownedQuery()->find($arguments['path_id'] ?? $arguments['conversation_path_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Conversation path not found'];
        }
        $id = $row->id;
        $row->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'path_list',
                'description' => 'List conversation paths and their inbound phone numbers',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'path_get',
                'description' => 'Get one conversation path',
                'strict' => true,
                'parameters' => [
                    ['name' => 'path_id', 'type' => 'integer', 'required' => true, 'description' => 'Conversation path id'],
                ],
            ],
            [
                'name' => 'path_create',
                'description' => 'Create a conversation path. After create, the app opens the editor. Optional inbound_number owns that DID.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Path name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Description'],
                    ['name' => 'inbound_number', 'type' => 'string', 'required' => false, 'description' => 'Twilio inbound DID for this path'],
                ],
            ],
            [
                'name' => 'path_update',
                'description' => 'Update a conversation path this account owns. Pass nodes as JSON to replace the graph. Fetch the path skill before editing nodes.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'path_id', 'type' => 'integer', 'required' => true, 'description' => 'Conversation path id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Path name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Description'],
                    ['name' => 'inbound_number', 'type' => 'string', 'required' => false, 'description' => 'Twilio inbound DID'],
                    ['name' => 'nodes', 'type' => 'string', 'required' => false, 'description' => 'JSON array of path nodes. path_get returns the current array. Replace the whole graph.'],
                ],
            ],
            [
                'name' => 'path_delete',
                'description' => 'Delete a conversation path',
                'strict' => true,
                'parameters' => [
                    ['name' => 'path_id', 'type' => 'integer', 'required' => true, 'description' => 'Conversation path id'],
                ],
            ],
        ];
    }

    private function seesAll(): bool
    {
        return $this->user && (CatalogAccess::isCatalogAdmin($this->user) || (method_exists($this->user, 'isAdmin') && $this->user->isAdmin()));
    }

    private function ownedQuery()
    {
        $query = ConversationPath::query();
        if (! $this->seesAll()) {
            $query->where('user_id', $this->user?->id ?: 0);
        }

        return $query;
    }

    private function present(ConversationPath $row, ConversationPathInboundService $inbound, bool $full = false): array
    {
        $numbers = $inbound->numbersOnPath($row);
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'description' => $row->description,
            'inbound_numbers' => $numbers,
            'inbound_number' => $numbers[0] ?? null,
            'node_count' => count($inbound->nodeList($row->nodes)),
        ];
        if ($full) {
            $data['nodes'] = $inbound->nodeList($row->nodes);
        }

        return $data;
    }
}
