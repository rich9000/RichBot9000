<?php

namespace App\Http\Controllers;

use App\Models\McpServer;
use App\Models\McpServerResource;
use App\Models\PageNote;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class McpServerController extends Controller
{
    public function index(Request $request, McpServerService $service)
    {
        $query = McpServer::query()
            ->with([
                'assistants' => function ($assistants) {
                    $assistants->select('assistants.id', 'assistants.name')->orderBy('assistants.name');
                },
                'orchestrator:id,name',
            ])
            ->withCount(['assistants', 'tools', 'resources'])
            ->orderBy('name')
            ->orderBy('id');
        if (! CatalogAccess::isCatalogAdmin($request->user())) {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json([
            'servers' => $query->get()->map(fn (McpServer $row) => $service->listRow($row))->values(),
            'mcp_url' => url('/mcp'),
            'oauth_authorize_url' => url('/mcp/oauth/authorize'),
            'oauth_token_url' => url('/mcp/oauth/token'),
        ]);
    }

    public function store(Request $request, McpServerService $service)
    {
        $validated = $this->validated($request);
        $server = $service->create($request->user(), $validated);

        return response()->json($service->payload($server), 201);
    }

    public function show(Request $request, McpServer $mcpServer, McpServerService $service)
    {
        $this->assertManage($request, $mcpServer);

        return response()->json($service->payload($mcpServer));
    }

    public function update(Request $request, McpServer $mcpServer, McpServerService $service)
    {
        $this->assertManage($request, $mcpServer);
        $validated = $this->validated($request, false);
        $server = $service->update($request->user(), $mcpServer, $validated);

        return response()->json($service->payload($server));
    }

    public function destroy(Request $request, McpServer $mcpServer)
    {
        $this->assertManage($request, $mcpServer);
        $mcpServer->delete();

        return response()->json(['message' => 'MCP server deleted.']);
    }

    public function syncTools(Request $request, McpServer $mcpServer, McpServerService $service)
    {
        $this->assertManage($request, $mcpServer);
        $service->refreshOrchestrator($request->user(), $mcpServer);

        return response()->json($service->payload($service->fresh($mcpServer)));
    }

    public function mintToken(Request $request, McpServer $mcpServer, McpServerService $service)
    {
        $this->assertManage($request, $mcpServer);
        $validated = $request->validate(['name' => 'nullable|string|max:80']);

        return response()->json($service->mintToken($request->user(), $mcpServer, $validated['name'] ?? null));
    }

    public function storeResource(Request $request, McpServer $mcpServer, McpServerService $service)
    {
        $this->assertManage($request, $mcpServer);
        $validated = $request->validate([
            'kind' => 'required|in:text,page_note,media,url,dynamic,document',
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'uri' => 'nullable|string|max:500',
            'mime' => 'nullable|string|max:120',
            'page_note_id' => 'nullable|integer|exists:page_notes,id',
            'media_id' => 'nullable|integer|exists:media,id',
            'document_id' => 'nullable|integer|exists:documents,id',
            'tool_id' => 'nullable|integer|exists:tools,id',
            'url' => 'nullable|string|max:2000',
            'body' => 'nullable|string',
        ]);
        $resource = $service->addResource($request->user(), $mcpServer, $validated);

        return response()->json($resource, 201);
    }

    public function destroyResource(Request $request, McpServer $mcpServer, McpServerResource $mcpServerResource)
    {
        $this->assertManage($request, $mcpServer);
        if ((int) $mcpServerResource->mcp_server_id !== (int) $mcpServer->id) {
            abort(404);
        }
        $mcpServerResource->delete();

        return response()->json(['message' => 'Resource removed.']);
    }

    public function notes(Request $request)
    {
        $query = PageNote::query()->orderByDesc('id');
        if (! CatalogAccess::isCatalogAdmin($request->user())) {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json($query->limit(200)->get(['id', 'title', 'type', 'status']));
    }

    public function media(Request $request)
    {
        $query = \App\Models\Media::query()->orderByDesc('id');
        if (! CatalogAccess::isCatalogAdmin($request->user()) && Schema::hasColumn('media', 'user_id')) {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json($query->limit(200)->get(['id', 'type', 'file_path']));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating = true): array
    {
        if ($request->input('orchestrator_id') === '' || $request->input('orchestrator_id') === '0') {
            $request->merge(['orchestrator_id' => null]);
        }

        $data = $request->validate([
            'name' => ($creating ? 'required' : 'sometimes|required').'|string|max:255',
            'slug' => 'nullable|string|max:80',
            'description' => 'nullable|string',
            'status' => 'nullable|in:active,disabled',
            'expose_tools' => 'nullable|boolean',
            'expose_prompts' => 'nullable|boolean',
            'expose_resources' => 'nullable|boolean',
            'assistant_ids' => 'nullable|array',
            'assistant_ids.*' => 'integer|exists:assistants,id',
            'orchestrator_id' => 'nullable|integer|exists:orchestrators,id',
            'extra_tool_ids' => 'nullable|array',
            'extra_tool_ids.*' => 'integer|exists:tools,id',
        ]);

        return $data;
    }

    private function assertManage(Request $request, McpServer $server): void
    {
        if (! CatalogAccess::mayManageMcpServer($request->user(), $server)) {
            abort(403, 'You cannot manage this MCP server.');
        }
    }
}
