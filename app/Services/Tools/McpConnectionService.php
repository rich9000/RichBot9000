<?php

namespace App\Services\Tools;

use App\Models\McpConnection;
use App\Models\Parameter;
use App\Models\Tool;
use App\Models\ToolGroup;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class McpConnectionService
{
    public function createUserConnection(User $user, array $data): McpConnection
    {
        $group = ToolGroup::query()->create([
            'name' => 'MCP: '.($data['name'] ?? 'Server'),
            'description' => 'Tools synced from '.$data['server_url'],
            'type' => ToolGroup::TYPE_USER,
            'user_id' => $user->id,
        ]);
        $group->users()->syncWithoutDetaching([$user->id]);

        $connection = McpConnection::query()->create([
            'scope' => 'user',
            'user_id' => $user->id,
            'name' => $data['name'],
            'server_url' => $data['server_url'],
            'auth_type' => $data['auth_type'] ?? 'bearer',
            'access_token' => ! empty($data['access_token']) ? Crypt::encryptString($data['access_token']) : null,
            'oauth_authorize_url' => $data['oauth_authorize_url'] ?? null,
            'oauth_token_url' => $data['oauth_token_url'] ?? null,
            'oauth_client_id' => $data['oauth_client_id'] ?? null,
            'oauth_client_secret' => ! empty($data['oauth_client_secret']) ? Crypt::encryptString($data['oauth_client_secret']) : null,
            'oauth_scopes' => $data['oauth_scopes'] ?? null,
            'status' => 'pending',
            'tool_group_id' => $group->id,
        ]);

        return $connection;
    }

    public function createSystemConnection(User $admin, array $data): McpConnection
    {
        $group = ToolGroup::query()->create([
            'name' => 'MCP system: '.($data['name'] ?? 'Server'),
            'description' => 'System MCP '.$data['server_url'],
            'type' => ToolGroup::TYPE_TEAM,
            'user_id' => $admin->id,
        ]);

        return McpConnection::query()->create([
            'scope' => 'system',
            'user_id' => null,
            'name' => $data['name'],
            'server_url' => $data['server_url'],
            'auth_type' => $data['auth_type'] ?? 'bearer',
            'access_token' => ! empty($data['access_token']) ? Crypt::encryptString($data['access_token']) : null,
            'oauth_authorize_url' => $data['oauth_authorize_url'] ?? null,
            'oauth_token_url' => $data['oauth_token_url'] ?? null,
            'oauth_client_id' => $data['oauth_client_id'] ?? null,
            'oauth_client_secret' => ! empty($data['oauth_client_secret']) ? Crypt::encryptString($data['oauth_client_secret']) : null,
            'oauth_scopes' => $data['oauth_scopes'] ?? null,
            'status' => 'pending',
            'tool_group_id' => $group->id,
        ]);
    }

    public function sync(McpConnection $connection): McpConnection
    {
        try {
            $remoteTools = app(McpClient::class)->listTools($connection);
            $keepIds = [];
            $prefix = Str::slug($connection->name, '_');
            if ($prefix === '') {
                $prefix = 'mcp'.$connection->id;
            }

            foreach ($remoteTools as $remote) {
                $remoteName = $remote['name'] ?? null;
                if (! $remoteName) {
                    continue;
                }
                $localName = $this->uniqueLocalName($prefix.'_'.$remoteName, $connection);
                $inputSchema = $remote['inputSchema'] ?? $remote['input_schema'] ?? [];
                $properties = $inputSchema['properties'] ?? [];
                $required = $inputSchema['required'] ?? [];

                $tool = Tool::query()->updateOrCreate(
                    [
                        'mcp_connection_id' => $connection->id,
                        'remote_name' => $remoteName,
                    ],
                    [
                        'name' => $localName,
                        'description' => $remote['description'] ?? $remoteName,
                        'strict' => false,
                        'source' => 'mcp',
                        'executor_class' => null,
                        'executor_method' => $localName,
                    ]
                );

                $tool->parameters()->delete();
                foreach ($properties as $paramName => $schema) {
                    Parameter::query()->create([
                        'tool_id' => $tool->id,
                        'name' => $paramName,
                        'type' => $schema['type'] ?? 'string',
                        'description' => $schema['description'] ?? null,
                        'required' => in_array($paramName, $required, true),
                    ]);
                }

                $keepIds[] = $tool->id;
            }

            if ($connection->tool_group_id) {
                $connection->toolGroup->tools()->sync($keepIds);
            }

            Tool::query()
                ->where('mcp_connection_id', $connection->id)
                ->whereNotIn('id', $keepIds ?: [0])
                ->delete();

            $connection->update([
                'status' => 'connected',
                'last_synced_at' => now(),
                'last_error' => null,
            ]);
        } catch (\Throwable $e) {
            $connection->update([
                'status' => 'error',
                'last_error' => $e->getMessage(),
            ]);
            throw $e;
        }

        return $connection->fresh(['toolGroup.tools.parameters']);
    }

    public function refreshAccessToken(McpConnection $connection): void
    {
        if (! $connection->oauth_token_url || ! $connection->refresh_token) {
            throw new RuntimeException('No OAuth refresh token on this connection.');
        }

        $refresh = $this->decrypt($connection->refresh_token);
        $secret = $connection->oauth_client_secret ? $this->decrypt($connection->oauth_client_secret) : null;

        $response = Http::asForm()->post($connection->oauth_token_url, array_filter([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => $connection->oauth_client_id,
            'client_secret' => $secret,
        ]));

        if (! $response->successful()) {
            throw new RuntimeException('OAuth refresh failed: HTTP '.$response->status());
        }

        $data = $response->json();
        $updates = [
            'access_token' => Crypt::encryptString($data['access_token']),
            'status' => 'connected',
        ];
        if (! empty($data['refresh_token'])) {
            $updates['refresh_token'] = Crypt::encryptString($data['refresh_token']);
        }
        if (! empty($data['expires_in'])) {
            $updates['token_expires_at'] = now()->addSeconds((int) $data['expires_in']);
        }
        $connection->update($updates);
    }

    public function storeAuthorizationCode(McpConnection $connection, string $code, string $redirectUri): void
    {
        if (! $connection->oauth_token_url) {
            throw new RuntimeException('This connection has no token URL.');
        }

        $secret = $connection->oauth_client_secret ? $this->decrypt($connection->oauth_client_secret) : null;
        $response = Http::asForm()->post($connection->oauth_token_url, array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $connection->oauth_client_id,
            'client_secret' => $secret,
        ]));

        if (! $response->successful()) {
            throw new RuntimeException('OAuth token exchange failed: HTTP '.$response->status());
        }

        $data = $response->json();
        $connection->update([
            'access_token' => Crypt::encryptString($data['access_token']),
            'refresh_token' => ! empty($data['refresh_token']) ? Crypt::encryptString($data['refresh_token']) : $connection->refresh_token,
            'token_expires_at' => ! empty($data['expires_in']) ? now()->addSeconds((int) $data['expires_in']) : null,
            'auth_type' => 'oauth2',
            'status' => 'connected',
        ]);
    }

    private function uniqueLocalName(string $desired, McpConnection $connection): string
    {
        $base = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $desired) ?: 'mcp_tool');
        $name = $base;
        $i = 2;
        while (Tool::query()->where('name', $name)->where(function ($q) use ($connection) {
            $q->whereNull('mcp_connection_id')->orWhere('mcp_connection_id', '!=', $connection->id);
        })->exists()) {
            $name = $base.'_'.$i;
            $i++;
        }

        return $name;
    }

    private function decrypt(?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return $value;
        }
    }
}
