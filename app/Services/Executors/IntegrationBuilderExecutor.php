<?php

namespace App\Services\Executors;

use App\Models\Integration;
use Exception;
use Illuminate\Support\Facades\Validator;

class IntegrationBuilderExecutor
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

    public function integration_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->visibleQuery()->orderByDesc('id')->get()->map(fn (Integration $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function integration_get($arguments)
    {
        $row = $this->findOwned($arguments['integration_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Integration not found'];
        }

        return ['success' => true, 'data' => $this->present($row)];
    }

    public function integration_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'service' => 'required|string|max:255',
            'service_type' => 'nullable|string|max:255',
            'auth_type' => 'nullable|string|max:255',
            'scope' => 'nullable|in:user,system',
            'server_url' => 'nullable|string|max:255',
            'api_key' => 'nullable|string|max:255',
            'username' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $row = Integration::create([
                'user_id' => $this->user->id,
                'scope' => $arguments['scope'] ?? 'user',
                'service' => $arguments['service'],
                'service_type' => $arguments['service_type'] ?? 'api',
                'auth_type' => $arguments['auth_type'] ?? 'api_key',
                'server_url' => $arguments['server_url'] ?? null,
                'api_key' => $arguments['api_key'] ?? null,
                'username' => $arguments['username'] ?? null,
            ]);

            return ['success' => true, 'data' => $this->present($row)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function integration_update($arguments)
    {
        $row = $this->findOwned($arguments['integration_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Integration not found'];
        }
        $payload = [];
        foreach (['service', 'service_type', 'auth_type', 'scope', 'server_url', 'api_key', 'username'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if ($payload) {
            $row->update($payload);
        }

        return ['success' => true, 'data' => $this->present($row->fresh())];
    }

    public function integration_delete($arguments)
    {
        $row = $this->findOwned($arguments['integration_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Integration not found'];
        }
        $id = $row->id;
        $row->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'integration_list',
                'description' => 'List this user\'s integrations. Secrets are not returned.',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'integration_get',
                'description' => 'Get one integration. Secrets are not returned.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'integration_id', 'type' => 'integer', 'required' => true, 'description' => 'Integration id'],
                ],
            ],
            [
                'name' => 'integration_create',
                'description' => 'Create an integration. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'service', 'type' => 'string', 'required' => true, 'description' => 'Service name'],
                    ['name' => 'service_type', 'type' => 'string', 'required' => false, 'description' => 'api, webhook, etc'],
                    ['name' => 'auth_type', 'type' => 'string', 'required' => false, 'description' => 'api_key, bearer, basic'],
                    ['name' => 'scope', 'type' => 'string', 'required' => false, 'description' => 'user or system'],
                    ['name' => 'server_url', 'type' => 'string', 'required' => false, 'description' => 'Base URL'],
                    ['name' => 'api_key', 'type' => 'string', 'required' => false, 'description' => 'API key'],
                    ['name' => 'username', 'type' => 'string', 'required' => false, 'description' => 'Username'],
                ],
            ],
            [
                'name' => 'integration_update',
                'description' => 'Update an integration this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'integration_id', 'type' => 'integer', 'required' => true, 'description' => 'Integration id'],
                    ['name' => 'service', 'type' => 'string', 'required' => false, 'description' => 'Service name'],
                    ['name' => 'service_type', 'type' => 'string', 'required' => false, 'description' => 'Type'],
                    ['name' => 'auth_type', 'type' => 'string', 'required' => false, 'description' => 'Auth type'],
                    ['name' => 'server_url', 'type' => 'string', 'required' => false, 'description' => 'Base URL'],
                    ['name' => 'api_key', 'type' => 'string', 'required' => false, 'description' => 'API key'],
                ],
            ],
            [
                'name' => 'integration_delete',
                'description' => 'Delete an integration this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'integration_id', 'type' => 'integer', 'required' => true, 'description' => 'Integration id'],
                ],
            ],
        ];
    }

    private function visibleQuery()
    {
        $query = Integration::query();
        if ($this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin()) {
            return $query;
        }

        return $query->where('user_id', $this->user->id);
    }

    private function findOwned($id): ?Integration
    {
        if (! $id || ! $this->user) {
            return null;
        }

        return $this->visibleQuery()->find($id);
    }

    private function present(Integration $row): array
    {
        return [
            'id' => $row->id,
            'service' => $row->service,
            'service_type' => $row->service_type,
            'auth_type' => $row->auth_type,
            'scope' => $row->scope,
            'server_url' => $row->server_url,
            'username' => $row->username,
            'has_api_key' => (bool) $row->getRawOriginal('api_key'),
        ];
    }
}
