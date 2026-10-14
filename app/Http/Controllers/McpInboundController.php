<?php

namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\McpServer;
use App\Models\McpServerResource;
use App\Models\Tool;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use App\Services\Tools\McpServerService;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

class McpInboundController extends Controller
{
    public function handle(Request $request, ToolDispatcher $dispatcher, McpServerService $mcp, ?string $slug = null)
    {
        if ($request->isMethod('OPTIONS')) {
            return McpOAuthController::cors(response('', 204));
        }

        if ($request->isMethod('GET')) {
            return McpOAuthController::cors(response('', 405)->header('Allow', 'POST, OPTIONS'));
        }

        $user = $this->authenticate($request);
        if (! $user) {
            $error = $request->bearerToken() ? 'invalid_token' : 'invalid_request';
            $description = $request->bearerToken()
                ? 'The access token is missing, invalid, or expired.'
                : 'Authentication required.';

            return McpOAuthController::challenge($error, $description);
        }

        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return McpOAuthController::challenge('invalid_token', 'MCP requires a personal access token.');
        }

        $context = $this->contextFromAbilities($token->abilities ?? []);
        $server = null;
        $assistant = null;

        if ($context['server_id']) {
            $server = McpServer::with(['assistants.tools.parameters', 'tools.parameters', 'resources.pageNote', 'resources.media', 'resources.document.tool', 'resources.tool.parameters'])
                ->find($context['server_id']);
            if (! $server || ! $server->isActive()) {
                abort(403, 'MCP server not found.');
            }
            if (! CatalogAccess::mayUseMcpServer($user, $server)) {
                abort(403, 'You are not allowed to use this MCP server.');
            }
            if ($slug && ! $this->slugMatches($server, $slug)) {
                return $this->err($request->input('id', 1), -32001, 'Token does not match this MCP server.');
            }
        } elseif ($context['assistant_id']) {
            $assistant = Assistant::with('tools.parameters')->find($context['assistant_id']);
            if (! $assistant) {
                abort(403, 'Assistant not found.');
            }
            if (! CatalogAccess::mayUseAssistant($user, $assistant)) {
                abort(403, 'You are not allowed to use this assistant.');
            }
        } else {
            abort(403, 'Token is missing MCP scope. Expected ability: mcp:server:{id}');
        }

        $payload = $request->all();
        $method = $payload['method'] ?? null;
        $id = $payload['id'] ?? 1;
        $params = $payload['params'] ?? [];

        if ($method === 'initialize') {
            $caps = [];
            if (! $server || $server->expose_tools) {
                $caps['tools'] = ['listChanged' => false];
            }
            if (! $server || $server->expose_prompts) {
                $caps['prompts'] = ['listChanged' => false];
            }
            if (! $server || $server->expose_resources) {
                $caps['resources'] = ['listChanged' => false, 'subscribe' => false];
            }

            return $this->ok($id, [
                'protocolVersion' => $params['protocolVersion'] ?? '2025-03-26',
                'capabilities' => $caps === [] ? new \stdClass() : $caps,
                'serverInfo' => [
                    'name' => $server?->name ?: 'RichBot MCP',
                    'version' => '1.0.0',
                ],
            ]);
        }

        if ($method === 'notifications/initialized') {
            return McpOAuthController::cors(response('', 202));
        }

        if ($method === 'ping') {
            return $this->ok($id, new \stdClass());
        }

        if ($method === 'tools/list') {
            if ($server && ! $server->expose_tools) {
                return $this->ok($id, ['tools' => []]);
            }

            return $this->ok($id, ['tools' => $this->listTools($server, $assistant)]);
        }

        if ($method === 'tools/call') {
            $name = $params['name'] ?? '';
            $arguments = $params['arguments'] ?? [];
            try {
                $callAssistant = $assistant;
                if ($server && ! $callAssistant) {
                    $match = $this->findPublishedTool($server, (string) $name);
                    $assistantId = $match?->pivot?->assistant_id;
                    if ($assistantId) {
                        $callAssistant = Assistant::find($assistantId);
                    }
                }
                $result = $dispatcher->execute(
                    (string) $name,
                    $user,
                    is_array($arguments) ? $arguments : [],
                    $callAssistant,
                    null,
                    null,
                    false,
                    false,
                    $server
                );
            } catch (\Throwable $e) {
                return $this->err($id, -32000, $e->getMessage());
            }

            $text = is_string($result) ? $result : json_encode($result);

            return $this->ok($id, [
                'content' => [['type' => 'text', 'text' => $text]],
            ]);
        }

        if ($method === 'prompts/list') {
            if ($server && ! $server->expose_prompts) {
                return $this->ok($id, ['prompts' => []]);
            }

            return $this->ok($id, ['prompts' => $mcp->mcpPromptList($server, $assistant)]);
        }

        if ($method === 'prompts/get') {
            $name = (string) ($params['name'] ?? '');
            if ($server && ! $server->expose_prompts) {
                return $this->err($id, -32602, 'Unknown prompt: '.$name);
            }
            $prompt = $mcp->findPrompt($server, $assistant, $name);
            if (! $prompt) {
                return $this->err($id, -32602, 'Unknown prompt: '.$name);
            }

            return $this->ok($id, [
                'description' => $prompt['description'] ?? $name,
                'messages' => [[
                    'role' => 'user',
                    'content' => ['type' => 'text', 'text' => $prompt['body'] ?? ''],
                ]],
            ]);
        }

        if ($method === 'resources/list' || $method === 'resources/templates/list') {
            if ($server && ! $server->expose_resources) {
                return $this->ok($id, $method === 'resources/templates/list' ? ['resourceTemplates' => []] : ['resources' => []]);
            }
            if ($method === 'resources/templates/list') {
                return $this->ok($id, ['resourceTemplates' => []]);
            }

            return $this->ok($id, ['resources' => $this->listResources($mcp, $server, $assistant)]);
        }

        if ($method === 'resources/read') {
            $uri = (string) ($params['uri'] ?? '');
            try {
                $read = $this->readResource($mcp, $dispatcher, $user, $server, $assistant, $uri);
            } catch (\Throwable $e) {
                return $this->err($id, -32000, $e->getMessage());
            }

            return $this->ok($id, ['contents' => [$read]]);
        }

        return $this->err($id, -32601, 'Method not found: '.(string) $method);
    }

    private function authenticate(Request $request): ?User
    {
        $bearer = $request->bearerToken();
        if (! $bearer) {
            return null;
        }
        $token = PersonalAccessToken::findToken($bearer);
        if (! $token || ! $token->tokenable instanceof User) {
            return null;
        }
        $user = $token->tokenable;
        $user->withAccessToken($token);
        Auth::setUser($user);
        $token->forceFill(['last_used_at' => now()])->save();

        return $user;
    }

    /**
     * @param  array<int, string>  $abilities
     * @return array{server_id: ?int, assistant_id: ?int}
     */
    private function contextFromAbilities(array $abilities): array
    {
        $serverId = null;
        $assistantId = null;
        foreach ($abilities as $ability) {
            if (! is_string($ability)) {
                continue;
            }
            if (str_starts_with($ability, 'mcp:server:')) {
                $id = (int) substr($ability, strlen('mcp:server:'));
                $serverId = $id > 0 ? $id : null;
            }
            if (str_starts_with($ability, 'mcp:assistant:')) {
                $id = (int) substr($ability, strlen('mcp:assistant:'));
                $assistantId = $id > 0 ? $id : null;
            }
        }

        return ['server_id' => $serverId, 'assistant_id' => $assistantId];
    }

    private function listTools(?McpServer $server, ?Assistant $assistant): array
    {
        $tools = collect($server ? $server->tools : ($assistant?->tools ?? []));
        $used = [];

        return $tools->map(function (Tool $tool) use (&$used) {
            $properties = [];
            $required = [];
            foreach ($tool->parameterRows() as $param) {
                $properties[$param->name] = [
                    'type' => $param->type ?: 'string',
                    'description' => $param->description ?: $param->name,
                ];
                if ($param->required) {
                    $required[] = $param->name;
                }
            }
            $name = $tool->executor_method ?: $tool->name;
            if (isset($used[$name])) {
                $name = $name.'_'.$tool->id;
            }
            $used[$name] = true;

            return [
                'name' => $name,
                'description' => $tool->description ?: $tool->name,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $this->jsonObject($properties),
                    'required' => array_values($required),
                ],
            ];
        })->values()->all();
    }

    private function findPublishedTool(McpServer $server, string $name): ?Tool
    {
        $needle = strtolower(str_replace([' ', '-'], '_', $name));
        foreach ($server->tools as $tool) {
            $candidates = [
                strtolower(str_replace([' ', '-'], '_', (string) ($tool->executor_method ?: ''))),
                strtolower(str_replace([' ', '-'], '_', (string) $tool->name)),
                strtolower(str_replace([' ', '-'], '_', (string) ($tool->remote_name ?: ''))),
                strtolower(($tool->executor_method ?: $tool->name).'_'.$tool->id),
            ];
            if (in_array($needle, $candidates, true)) {
                return $tool;
            }
        }

        return null;
    }

    private function listResources(McpServerService $mcp, ?McpServer $server, ?Assistant $assistant): array
    {
        $out = [];
        if (! $server || $server->expose_prompts) {
            foreach ($mcp->promptResources($server, $assistant) as $resource) {
                $out[] = $resource;
            }
        }
        $tools = $server ? $server->tools : ($assistant?->tools ?? collect());
        foreach ($tools as $tool) {
            $name = $tool->executor_method ?: $tool->name;
            $out[] = [
                'uri' => 'richbot://tools/'.$tool->id.'/schema',
                'name' => $name.' docs',
                'description' => 'How to call '.$name,
                'mimeType' => 'application/json',
            ];
        }
        if ($server) {
            foreach ($server->resources as $resource) {
                $out[] = [
                    'uri' => $resource->publicUri(),
                    'name' => $resource->name,
                    'description' => $resource->description ?: $resource->kind,
                    'mimeType' => $resource->mime ?: 'text/plain',
                ];
            }
        }

        return $out;
    }

    /**
     * @return array{uri: string, mimeType: string, text: string}
     */
    private function readResource(McpServerService $mcp, ToolDispatcher $dispatcher, $user, ?McpServer $server, ?Assistant $assistant, string $uri): array
    {
        if (preg_match('#^richbot://prompts/(.+)$#', $uri, $m)) {
            $prompt = $mcp->findPrompt($server, $assistant, rawurldecode($m[1]));
            if (! $prompt || ($server && ! $server->expose_prompts)) {
                throw new \RuntimeException('Unknown prompt URI.');
            }

            return [
                'uri' => $uri,
                'mimeType' => 'text/markdown',
                'text' => (string) ($prompt['body'] ?? ''),
            ];
        }
        if (preg_match('#^richbot://tools/(\d+)/schema$#', $uri, $m)) {
            $tool = $server
                ? $server->tools->firstWhere('id', (int) $m[1])
                : ($assistant?->tools->firstWhere('id', (int) $m[1]));
            if (! $tool) {
                throw new \RuntimeException('Unknown tool docs URI.');
            }

            return [
                'uri' => $uri,
                'mimeType' => 'application/json',
                'text' => json_encode($this->toolDoc($tool), JSON_PRETTY_PRINT),
            ];
        }

        $resource = null;
        if ($server) {
            $resource = $server->resources->first(fn (McpServerResource $row) => $row->publicUri() === $uri || $row->uri === $uri);
            if (! $resource && preg_match('#/resources/(\d+)$#', $uri, $m)) {
                $resource = $server->resources->firstWhere('id', (int) $m[1]);
            }
        }
        if (! $resource) {
            throw new \RuntimeException('Unknown resource URI.');
        }

        $text = $this->resourceBody($dispatcher, $user, $server, $resource);

        return [
            'uri' => $uri,
            'mimeType' => $resource->mime ?: 'text/plain',
            'text' => $text,
        ];
    }

    private function resourceBody(ToolDispatcher $dispatcher, $user, ?McpServer $server, McpServerResource $resource): string
    {
        if ($resource->kind === 'page_note') {
            $note = $resource->pageNote;
            if (! $note) {
                return '';
            }

            return '# '.$note->title."\n\n".(string) $note->body;
        }
        if ($resource->kind === 'url') {
            return (string) $resource->url;
        }
        if ($resource->kind === 'media') {
            $media = $resource->media;
            $path = (string) ($media?->file_path ?? '');
            foreach ([storage_path('app/public/'.$path), storage_path('app/'.$path), $path] as $candidate) {
                if ($path && is_file($candidate) && is_readable($candidate)) {
                    $raw = file_get_contents($candidate);
                    if ($raw !== false && ! preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', substr($raw, 0, 800))) {
                        return $raw;
                    }

                    return json_encode(['file' => basename($path), 'bytes' => strlen((string) $raw), 'note' => 'Binary file; use the original path on RichBot.']);
                }
            }

            return json_encode(['file' => $path, 'missing' => true]);
        }
        if ($resource->kind === 'document') {
            $document = $resource->document;
            if (! $document) {
                return '';
            }
            if ($document->source === 'tool' && $document->tool_id) {
                if (! CatalogAccess::mayAttachTool($user, (int) $document->tool_id)) {
                    return json_encode(['error' => 'That tool is not available.']);
                }
                $tool = $document->tool;
                $name = $tool?->executor_method ?: $tool?->name;
                $result = $dispatcher->execute(
                    (string) $name,
                    $user,
                    [],
                    null,
                    null,
                    null,
                    false,
                    true,
                    null
                );

                return is_string($result) ? $result : json_encode($result);
            }
            if (filled($document->extracted_text)) {
                return (string) $document->extracted_text;
            }
            $path = $document->storagePath();
            if ($path) {
                $raw = (string) file_get_contents($path);
                if ($raw !== '' && ! preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', substr($raw, 0, 800))) {
                    return $raw;
                }
            }

            return json_encode(['document' => $document->name, 'note' => 'No extracted text.']);
        }
        if ($resource->kind === 'dynamic' && $resource->tool_id) {
            $tool = $resource->tool;
            $name = $tool?->executor_method ?: $tool?->name;
            $result = $dispatcher->execute(
                (string) $name,
                $user,
                [],
                null,
                null,
                null,
                false,
                true,
                $server
            );

            return is_string($result) ? $result : json_encode($result);
        }

        return (string) $resource->body;
    }

    private function toolDoc(Tool $tool): array
    {
        $properties = [];
        $required = [];
        foreach ($tool->parameterRows() as $param) {
            $properties[$param->name] = [
                'type' => $param->type ?: 'string',
                'description' => $param->description ?: $param->name,
            ];
            if ($param->required) {
                $required[] = $param->name;
            }
        }

        return [
            'name' => $tool->executor_method ?: $tool->name,
            'description' => $tool->description,
            'source' => $tool->source,
            'inputSchema' => [
                'type' => 'object',
                'properties' => $this->jsonObject($properties),
                'required' => array_values($required),
            ],
        ];
    }

    /**
     * JSON Schema "properties" must be an object. PHP json_encode([]) becomes [] and Cursor rejects it.
     *
     * @param  array<string, mixed>  $map
     */
    private function jsonObject(array $map): array|\stdClass
    {
        return $map === [] ? new \stdClass() : $map;
    }

    private function slugMatches(McpServer $server, string $slug): bool
    {
        if ($slug === $server->slug) {
            return true;
        }
        $aliases = [
            'aisolutions-kc-richbot900-management' => ['aisolutions-kc'],
        ];

        return in_array($slug, $aliases[$server->slug] ?? [], true);
    }

    private function ok($id, $result)
    {
        return McpOAuthController::cors(response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]));
    }

    private function err($id, int $code, string $message)
    {
        return McpOAuthController::cors(response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ]));
    }
}
