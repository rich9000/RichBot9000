<?php

namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\McpConnection;
use App\Models\Tool;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpConnectionService;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Http\Request;

class AdminCatalogController extends Controller
{
    public function users(Request $request)
    {
        $this->ensureAdmin($request);

        return response()->json(
            User::query()->orderBy('name')->get(['id', 'name', 'email'])
        );
    }

    public function assistants(Request $request)
    {
        $this->ensureAdmin($request);

        if ($request->boolean('picker')) {
            $assistants = Assistant::query()
                ->with(['tools:id,name'])
                ->orderBy('name')
                ->get(['id', 'name', 'user_id', 'is_public'])
                ->map(function (Assistant $assistant) {
                    return [
                        'id' => $assistant->id,
                        'name' => $assistant->name,
                        'user_id' => $assistant->user_id,
                        'is_public' => (bool) $assistant->is_public,
                        'tools' => $assistant->tools->map(fn ($tool) => [
                            'id' => $tool->id,
                            'name' => $tool->name,
                        ])->values(),
                    ];
                });

            return response()->json(['assistants' => $assistants]);
        }

        return response()->json([
            'assistants' => Assistant::with(['tools.parameters', 'tools.groups', 'model', 'assignedUsers', 'user'])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function assignAssistant(Request $request, Assistant $assistant)
    {
        $this->ensureAdmin($request);
        $validated = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'integer|exists:users,id',
            'is_public' => 'nullable|boolean',
        ]);
        $assistant->assignedUsers()->sync($validated['user_ids']);
        if (array_key_exists('is_public', $validated)) {
            $assistant->update(['is_public' => (bool) $validated['is_public']]);
        }

        return response()->json($assistant->load('assignedUsers'));
    }

    public function mcpConnections(Request $request)
    {
        $this->ensureAdmin($request);

        return response()->json(
            McpConnection::query()->with('toolGroup.tools')->orderBy('name')->get()
        );
    }

    public function storeMcpConnection(Request $request, McpConnectionService $service)
    {
        $this->ensureAdmin($request);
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

        $connection = $service->createSystemConnection($request->user(), $validated);
        if (($validated['auth_type'] ?? 'bearer') !== 'oauth2') {
            try {
                $service->sync($connection);
            } catch (\Throwable $e) {
                return response()->json(['connection' => $connection->fresh(), 'message' => $e->getMessage()], 201);
            }
        }

        return response()->json($connection->fresh(['toolGroup.tools']), 201);
    }

    public function syncMcpConnection(Request $request, McpConnection $mcpConnection, McpConnectionService $service)
    {
        $this->ensureAdmin($request);

        return response()->json($service->sync($mcpConnection));
    }

    public function destroyMcpConnection(Request $request, McpConnection $mcpConnection)
    {
        $this->ensureAdmin($request);
        $mcpConnection->tools()->delete();
        $mcpConnection->toolGroup?->delete();
        $mcpConnection->delete();

        return response()->json(['message' => 'Disconnected.']);
    }

    public function oauthStart(Request $request, McpConnection $mcpConnection)
    {
        $this->ensureAdmin($request);
        if (! $mcpConnection->oauth_authorize_url || ! $mcpConnection->oauth_client_id) {
            abort(422, 'OAuth URLs and client id are required.');
        }

        $state = bin2hex(random_bytes(16));
        cache()->put('mcp_oauth_outbound:'.$state, $mcpConnection->id, now()->addMinutes(15));

        $query = http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $mcpConnection->oauth_client_id,
            'redirect_uri' => url('/api/admin/mcp-connections/oauth/callback'),
            'scope' => $mcpConnection->oauth_scopes,
            'state' => $state,
        ]));

        return response()->json([
            'authorize_url' => $mcpConnection->oauth_authorize_url.(str_contains($mcpConnection->oauth_authorize_url, '?') ? '&' : '?').$query,
        ]);
    }

    public function testTool(Request $request, Tool $tool, ToolDispatcher $dispatcher)
    {
        $this->ensureAdmin($request);
        $result = $dispatcher->execute(
            $tool->executor_method ?: $tool->name,
            $request->user(),
            $request->input('parameters', []),
            null,
            null,
            null,
            true
        );

        return response()->json([
            'success' => true,
            'result' => $result,
            'tool_name' => $tool->name,
        ]);
    }

    private function ensureAdmin(Request $request): void
    {
        if (! CatalogAccess::isCatalogAdmin($request->user())) {
            abort(403, 'Catalog admin required.');
        }
    }
}
