<?php

namespace App\Services\Tools;

use App\Models\McpConnection;
use App\Models\Tool;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class McpClient
{
    public function listTools(McpConnection $connection): array
    {
        $result = $this->rpc($connection, 'tools/list', new \stdClass());

        return $result['tools'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function callTool(Tool $tool, array $arguments)
    {
        $connection = $tool->mcpConnection;
        if (! $connection) {
            throw new RuntimeException('MCP tool is missing its connection.');
        }

        $name = $tool->remote_name ?: $tool->name;
        $result = $this->rpc($connection, 'tools/call', [
            'name' => $name,
            'arguments' => $arguments ?: new \stdClass(),
        ]);

        return $result;
    }

    /**
     * @param  array<string, mixed>|object  $params
     */
    public function rpc(McpConnection $connection, string $method, $params = []): array
    {
        $token = $this->bearerToken($connection);
        $payload = [
            'jsonrpc' => '2.0',
            'id' => (string) uniqid('mcp', true),
            'method' => $method,
            'params' => $params,
        ];

        $request = Http::timeout(60)
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'MCP-Protocol-Version' => '2025-03-26',
            ]);

        if ($token) {
            $request = $request->withToken($token);
        }

        $response = $request->post($connection->server_url, $payload);

        if ($response->status() === 401 && $connection->refresh_token && $connection->oauth_token_url) {
            app(McpConnectionService::class)->refreshAccessToken($connection);
            $connection->refresh();
            $token = $this->bearerToken($connection);
            $request = Http::timeout(60)->acceptJson()->asJson();
            if ($token) {
                $request = $request->withToken($token);
            }
            $response = $request->post($connection->server_url, $payload);
        }

        if (! $response->successful()) {
            Log::warning('[McpClient] HTTP error', [
                'url' => $connection->server_url,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new RuntimeException('MCP server returned HTTP '.$response->status());
        }

        $json = $response->json();
        if (isset($json['error'])) {
            $message = is_array($json['error']) ? ($json['error']['message'] ?? 'MCP error') : (string) $json['error'];
            throw new RuntimeException($message);
        }

        return $json['result'] ?? [];
    }

    public function bearerToken(McpConnection $connection): ?string
    {
        if (! $connection->access_token) {
            return null;
        }

        try {
            return Crypt::decryptString($connection->access_token);
        } catch (\Throwable $e) {
            return $connection->access_token;
        }
    }
}
