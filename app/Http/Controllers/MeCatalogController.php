<?php

namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\McpConnection;
use App\Models\McpServer;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpConnectionService;
use App\Services\Tools\McpServerService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MeCatalogController extends Controller
{
    public function assistants(Request $request)
    {
        $user = $request->user();
        if ($request->boolean('picker')) {
            return response()->json(['assistants' => CatalogAccess::pickerAssistants($user)]);
        }

        $assistants = CatalogAccess::usableAssistantsQuery($user)->get()
            ->unique('id')
            ->values()
            ->map(function (Assistant $assistant) use ($user) {
                $row = $assistant->toArray();
                $row['readonly'] = CatalogAccess::isReadonlyAssistant($user, $assistant);
                $row['owned'] = (int) $assistant->user_id === (int) $user->id;

                return $row;
            });

        return response()->json(['assistants' => $assistants]);
    }

    public function tools(Request $request)
    {
        $tools = CatalogAccess::accessibleTools($request->user())->get();

        return response()->json($tools);
    }

    public function toolGroups(Request $request)
    {
        $groups = $request->user()->toolGroups()
            ->with(['tools.parameters'])
            ->orderBy('name')
            ->get();

        return response()->json($groups);
    }

    public function mintMcpToken(Request $request, Assistant $assistant, McpServerService $servers)
    {
        $user = $request->user();
        if (! CatalogAccess::mayUseAssistant($user, $assistant)) {
            abort(403, 'You cannot mint a token for this assistant.');
        }

        $validated = $request->validate([
            'name' => 'nullable|string|max:80',
        ]);

        $server = $servers->ensureForAssistant($user, $assistant);

        return response()->json($servers->mintToken(
            $user,
            $server,
            $validated['name'] ?? ('mcp-'.$assistant->name)
        ));
    }

    public function mcpConnections(Request $request)
    {
        $rows = McpConnection::query()
            ->where('scope', 'user')
            ->where('user_id', $request->user()->id)
            ->with('toolGroup')
            ->orderBy('name')
            ->get();

        return response()->json($rows);
    }

    public function storeMcpConnection(Request $request, McpConnectionService $service)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'server_url' => 'required|url',
            'auth_type' => 'nullable|in:bearer,none,oauth2',
            'access_token' => 'nullable|string',
            'oauth_authorize_url' => 'nullable|url',
            'oauth_token_url' => 'nullable|url',
            'oauth_client_id' => 'nullable|string',
            'oauth_client_secret' => 'nullable|string',
            'oauth_scopes' => 'nullable|string',
        ]);

        $connection = $service->createUserConnection($request->user(), $validated);

        if (($validated['auth_type'] ?? 'bearer') !== 'oauth2') {
            try {
                $service->sync($connection);
            } catch (\Throwable $e) {
                return response()->json([
                    'connection' => $connection->fresh(),
                    'message' => $e->getMessage(),
                ], 201);
            }
        }

        return response()->json($connection->fresh(['toolGroup.tools']), 201);
    }

    public function syncMcpConnection(Request $request, McpConnection $mcpConnection, McpConnectionService $service)
    {
        $this->assertOwnsConnection($request, $mcpConnection);
        $connection = $service->sync($mcpConnection);

        return response()->json($connection);
    }

    public function destroyMcpConnection(Request $request, McpConnection $mcpConnection)
    {
        $this->assertOwnsConnection($request, $mcpConnection);
        $mcpConnection->tools()->delete();
        $mcpConnection->toolGroup?->delete();
        $mcpConnection->delete();

        return response()->json(['message' => 'Disconnected.']);
    }

    public function oauthStart(Request $request, McpConnection $mcpConnection)
    {
        $this->assertOwnsConnection($request, $mcpConnection);
        if (! $mcpConnection->oauth_authorize_url || ! $mcpConnection->oauth_client_id) {
            throw ValidationException::withMessages(['oauth' => 'OAuth URLs and client id are required.']);
        }

        $state = bin2hex(random_bytes(16));
        cache()->put('mcp_oauth_outbound:'.$state, $mcpConnection->id, now()->addMinutes(15));

        $query = http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $mcpConnection->oauth_client_id,
            'redirect_uri' => url('/api/me/mcp-connections/oauth/callback'),
            'scope' => $mcpConnection->oauth_scopes,
            'state' => $state,
        ]));

        return response()->json([
            'authorize_url' => $mcpConnection->oauth_authorize_url.(str_contains($mcpConnection->oauth_authorize_url, '?') ? '&' : '?').$query,
        ]);
    }

    public function completeInboundOAuth(Request $request, McpServerService $servers)
    {
        $user = $request->user();
        $validated = $request->validate([
            'redirect_uri' => 'required|string',
            'state' => 'nullable|string',
            'scope' => 'nullable|string',
            'assistant_id' => 'nullable|integer|exists:assistants,id',
            'server_id' => 'nullable|integer|exists:mcp_servers,id',
            'code_challenge' => 'nullable|string',
            'code_challenge_method' => 'nullable|string',
            'resource' => 'nullable|string',
            'client_id' => 'nullable|string',
        ]);

        app(McpOAuthController::class)->assertSafeRedirectUri($validated['redirect_uri']);

        $scope = (string) ($validated['scope'] ?? '');
        $serverId = $validated['server_id'] ?? null;
        $assistantId = $validated['assistant_id'] ?? null;
        foreach (preg_split('/\s+/', $scope) as $part) {
            if (str_starts_with($part, 'mcp:server:')) {
                $serverId = (int) substr($part, strlen('mcp:server:'));
            }
            if (str_starts_with($part, 'mcp:assistant:')) {
                $assistantId = (int) substr($part, strlen('mcp:assistant:'));
            }
        }

        $server = null;
        if ($serverId) {
            $server = McpServer::findOrFail($serverId);
            if (! CatalogAccess::mayUseMcpServer($user, $server)) {
                abort(403);
            }
        } elseif ($assistantId) {
            $assistant = Assistant::findOrFail($assistantId);
            if (! CatalogAccess::mayUseAssistant($user, $assistant)) {
                abort(403);
            }
            $server = $servers->ensureForAssistant($user, $assistant);
        } else {
            $server = McpServer::query()->where('user_id', $user->id)->where('status', 'active')->orderBy('name')->first();
        }
        if (! $server) {
            abort(400, 'Create an MCP server first, then authorize the client.');
        }

        $code = bin2hex(random_bytes(24));
        cache()->put('mcp_oauth_code:'.$code, [
            'user_id' => $user->id,
            'server_id' => $server->id,
            'redirect_uri' => $validated['redirect_uri'],
            'code_challenge' => $request->input('code_challenge') ?: $request->query('code_challenge'),
            'code_challenge_method' => $request->input('code_challenge_method') ?: $request->query('code_challenge_method'),
            'resource' => $validated['resource'] ?? null,
            'client_id' => $validated['client_id'] ?? null,
        ], now()->addMinutes(10));

        $sep = str_contains($validated['redirect_uri'], '?') ? '&' : '?';

        return response()->json([
            'redirect' => $validated['redirect_uri'].$sep.http_build_query(array_filter([
                'code' => $code,
                'state' => $validated['state'] ?? null,
                'iss' => McpOAuthController::issuer(),
            ], fn ($value) => $value !== null && $value !== '')),
        ]);
    }

    private function assertOwnsConnection(Request $request, McpConnection $connection): void
    {
        if ($connection->scope !== 'user' || (int) $connection->user_id !== (int) $request->user()->id) {
            abort(403);
        }
    }
}
