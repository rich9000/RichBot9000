<?php

namespace App\Services\Tools;

use App\Models\Assistant;
use App\Models\McpServer;
use App\Models\McpServerResource;
use App\Models\Document;
use App\Models\Media;
use App\Models\Orchestrator;
use App\Models\PageNote;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class McpServerService
{
    public function create(User $user, array $data): McpServer
    {
        if (! empty($data['orchestrator_id'])) {
            $this->resolveOrchestrator($user, (int) $data['orchestrator_id']);
        }

        $server = McpServer::query()->create([
            'user_id' => $user->id,
            'orchestrator_id' => $data['orchestrator_id'] ?? null,
            'name' => $data['name'],
            'slug' => $this->uniqueSlug($data['slug'] ?? $data['name']),
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? 'active',
            'expose_tools' => $data['expose_tools'] ?? true,
            'expose_prompts' => $data['expose_prompts'] ?? true,
            'expose_resources' => $data['expose_resources'] ?? true,
        ]);

        $this->syncAttachments($user, $server, $data);

        return $this->fresh($server);
    }

    public function update(User $user, McpServer $server, array $data): McpServer
    {
        $updates = [];
        foreach (['name', 'description', 'status', 'expose_tools', 'expose_prompts', 'expose_resources'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (! empty($data['slug']) && $data['slug'] !== $server->slug) {
            $updates['slug'] = $this->uniqueSlug($data['slug'], $server->id);
        } elseif (! empty($data['name']) && $data['name'] !== $server->name && empty($data['slug'])) {
            $updates['slug'] = $this->uniqueSlug($data['name'], $server->id);
        }
        if ($updates) {
            $server->update($updates);
        }

        $this->syncAttachments($user, $server, $data);

        return $this->fresh($server);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function syncAttachments(User $user, McpServer $server, array $data): void
    {
        if (array_key_exists('orchestrator_id', $data)) {
            $this->setOrchestrator($user, $server, $data['orchestrator_id']);
        }

        $assistantIds = array_key_exists('assistant_ids', $data)
            ? collect($data['assistant_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values()->all()
            : null;

        if ($server->orchestrator_id) {
            $roster = $this->rosterAssistantIds($this->orchestratorFor($server), $user);
            if ($assistantIds === null) {
                $assistantIds = array_values(array_unique(array_merge(
                    $roster,
                    $server->assistants()->pluck('assistants.id')->all()
                )));
            } else {
                $assistantIds = array_values(array_unique(array_merge($roster, $assistantIds)));
            }
        }

        if ($assistantIds !== null) {
            $this->syncAssistants($user, $server, $assistantIds);
        }

        $extraIds = null;
        if (array_key_exists('extra_tool_ids', $data)) {
            $extraIds = collect($data['extra_tool_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values();
            foreach ($extraIds as $id) {
                if (! CatalogAccess::mayAttachTool($user, $id)) {
                    throw ValidationException::withMessages([
                        'extra_tool_ids' => 'You cannot attach tool '.$id.'.',
                    ]);
                }
            }
            $extraIds = $extraIds->all();
        }

        if ($assistantIds !== null || array_key_exists('extra_tool_ids', $data) || array_key_exists('orchestrator_id', $data)) {
            $this->rebuildPublishedTools($server, $extraIds);
        }
    }

    public function refreshOrchestrator(User $user, McpServer $server): void
    {
        if (! $server->orchestrator_id) {
            $this->rebuildPublishedTools($server);

            return;
        }

        $this->syncAttachments($user, $server, [
            'orchestrator_id' => $server->orchestrator_id,
        ]);
    }

    public function setOrchestrator(User $user, McpServer $server, mixed $id): void
    {
        $id = ($id === '' || $id === null) ? null : (int) $id;
        if (! $id) {
            if ($server->exists) {
                $server->orchestrator_id = null;
                $server->save();
            }

            return;
        }

        $orchestrator = $this->resolveOrchestrator($user, $id);
        $server->orchestrator_id = $orchestrator->id;
        if ($server->exists) {
            $server->save();
        }
        $server->setRelation('orchestrator', $orchestrator);
    }

    private function resolveOrchestrator(User $user, int $id): Orchestrator
    {
        $orchestrator = Orchestrator::query()->with(['primaryAssistant', 'assistants'])->find($id);
        if (! $orchestrator || ! CatalogAccess::mayAttachOrchestrator($user, $orchestrator)) {
            throw ValidationException::withMessages([
                'orchestrator_id' => 'You cannot attach that orchestrator.',
            ]);
        }

        return $orchestrator;
    }

    /**
     * @return array<int, int>
     */
    public function rosterAssistantIds(?Orchestrator $orchestrator, User $user): array
    {
        if (! $orchestrator) {
            return [];
        }

        $ids = collect();
        $primary = $orchestrator->primaryAssistant;
        if (! $primary && $orchestrator->primary_assistant_id) {
            $primary = Assistant::find($orchestrator->primary_assistant_id);
        }
        if ($primary && CatalogAccess::mayUseAssistant($user, $primary)) {
            $ids->push((int) $primary->id);
        }

        $orchestrator->loadMissing('assistants');
        foreach ($orchestrator->assistants as $assistant) {
            if ($assistant->pivot && ! $assistant->pivot->is_active) {
                continue;
            }
            if (CatalogAccess::mayUseAssistant($user, $assistant)) {
                $ids->push((int) $assistant->id);
            }
        }

        return $ids->unique()->values()->all();
    }

    /**
     * @return array<int, int>
     */
    private function orchestratorRosterIds(?Orchestrator $orchestrator): array
    {
        if (! $orchestrator) {
            return [];
        }
        $ids = collect();
        if ($orchestrator->primary_assistant_id) {
            $ids->push((int) $orchestrator->primary_assistant_id);
        }
        $orchestrator->loadMissing('assistants');
        foreach ($orchestrator->assistants as $assistant) {
            if ($assistant->pivot && ! $assistant->pivot->is_active) {
                continue;
            }
            $ids->push((int) $assistant->id);
        }

        return $ids->unique()->values()->all();
    }

    private function orchestratorFor(McpServer $server): ?Orchestrator
    {
        if ($server->relationLoaded('orchestrator')) {
            return $server->orchestrator;
        }

        return $server->orchestrator()->with(['primaryAssistant', 'assistants'])->first();
    }

    /**
     * @param  array<int, int>  $assistantIds
     */
    public function syncAssistants(User $user, McpServer $server, array $assistantIds): void
    {
        $ids = collect($assistantIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        foreach ($ids as $id) {
            $assistant = Assistant::find($id);
            if (! $assistant || ! CatalogAccess::mayUseAssistant($user, $assistant)) {
                throw ValidationException::withMessages([
                    'assistant_ids' => 'You cannot attach assistant '.$id.'.',
                ]);
            }
        }
        $server->assistants()->sync($ids->all());
    }

    /**
     * @param  array<int, int>|null  $extraToolIds
     */
    public function rebuildPublishedTools(McpServer $server, ?array $extraToolIds = null): void
    {
        if ($extraToolIds === null) {
            $extraToolIds = $server->tools()
                ->wherePivot('source', 'extra')
                ->pluck('tools.id')
                ->all();
        }

        $server->load(['assistants.tools', 'orchestrator.assistants']);
        $rosterIds = $this->orchestratorRosterIds($server->orchestrator);
        $rows = [];
        foreach ($server->assistants as $assistant) {
            $fromOrch = in_array((int) $assistant->id, $rosterIds, true);
            foreach ($assistant->tools as $tool) {
                if (! isset($rows[$tool->id])) {
                    $rows[$tool->id] = [
                        'source' => $fromOrch ? 'orchestrator' : 'assistant',
                        'assistant_id' => $assistant->id,
                    ];
                }
            }
        }
        foreach ($extraToolIds as $id) {
            $id = (int) $id;
            if ($id && ! isset($rows[$id])) {
                $rows[$id] = [
                    'source' => 'extra',
                    'assistant_id' => null,
                ];
            }
        }
        $server->tools()->sync($rows);
    }

    public function addResource(User $user, McpServer $server, array $data): McpServerResource
    {
        $kind = $data['kind'] ?? 'text';
        $pageNoteId = $data['page_note_id'] ?? null;
        $mediaId = $data['media_id'] ?? null;
        $documentId = $data['document_id'] ?? null;
        $toolId = $data['tool_id'] ?? null;

        if ($kind === 'page_note') {
            if (! $pageNoteId || ! CatalogAccess::mayAttachPageNote($user, (int) $pageNoteId)) {
                throw ValidationException::withMessages(['page_note_id' => 'That page note is not available.']);
            }
            $note = PageNote::find($pageNoteId);
            $data['name'] = $data['name'] ?? $note->title;
            $data['mime'] = $data['mime'] ?? 'text/markdown';
        }
        if ($kind === 'media') {
            if (! $mediaId) {
                throw ValidationException::withMessages(['media_id' => 'Pick a file.']);
            }
            $mediaQuery = Media::query()->where('id', $mediaId);
            if (Schema::hasColumn('media', 'user_id') && ! CatalogAccess::isCatalogAdmin($user)) {
                $mediaQuery->where('user_id', $user->id);
            }
            $media = $mediaQuery->first();
            if (! $media) {
                throw ValidationException::withMessages(['media_id' => 'That file is not available.']);
            }
            $data['name'] = $data['name'] ?? basename((string) ($media->file_path ?: 'file'));
        }
        if ($kind === 'document') {
            if (! $documentId || ! CatalogAccess::mayAttachDocument($user, (int) $documentId)) {
                throw ValidationException::withMessages(['document_id' => 'That document is not available.']);
            }
            $document = Document::find($documentId);
            $data['name'] = $data['name'] ?? $document->name;
            $data['mime'] = $data['mime'] ?? ($document->source === 'tool' ? 'application/json' : 'text/plain');
        }
        if ($kind === 'dynamic') {
            if (! $toolId || ! CatalogAccess::mayAttachTool($user, (int) $toolId)) {
                throw ValidationException::withMessages(['tool_id' => 'That tool is not available.']);
            }
            $data['mime'] = $data['mime'] ?? 'application/json';
        }

        return $server->resources()->create([
            'kind' => $kind,
            'name' => $data['name'] ?? 'Resource',
            'description' => $data['description'] ?? null,
            'uri' => $data['uri'] ?? null,
            'mime' => $data['mime'] ?? ($kind === 'text' ? 'text/plain' : 'application/json'),
            'page_note_id' => $pageNoteId,
            'media_id' => $mediaId,
            'document_id' => $documentId,
            'tool_id' => $toolId,
            'url' => $data['url'] ?? null,
            'body' => $data['body'] ?? null,
        ]);
    }

    public function ensureForAssistant(User $user, Assistant $assistant): McpServer
    {
        $existing = McpServer::query()
            ->where('user_id', $user->id)
            ->whereHas('assistants', fn ($q) => $q->where('assistants.id', $assistant->id))
            ->withCount('assistants')
            ->get()
            ->first(fn (McpServer $row) => (int) $row->assistants_count === 1);

        if ($existing) {
            $this->rebuildPublishedTools($existing);

            return $this->fresh($existing);
        }

        return $this->create($user, [
            'name' => $assistant->name.' MCP',
            'description' => 'Inbound MCP for '.$assistant->name,
            'assistant_ids' => [$assistant->id],
            'extra_tool_ids' => [],
        ]);
    }

    public function mintToken(User $user, McpServer $server, ?string $name = null): array
    {
        $token = $user->createToken(
            $name ?: ('mcp-server-'.$server->id),
            ['mcp:server:'.$server->id]
        );

        return [
            'token' => $token->plainTextToken,
            'mcp_url' => url('/mcp'),
            'oauth_authorize_url' => url('/mcp/oauth/authorize'),
            'oauth_token_url' => url('/mcp/oauth/token'),
            'ability' => 'mcp:server:'.$server->id,
            'scope' => 'mcp:server:'.$server->id,
            'server' => $this->payload($this->fresh($server)),
        ];
    }

    /**
     * List row only. The full payload includes tool schemas and prompt bodies and is for the detail page.
     */
    public function listRow(McpServer $server): array
    {
        $server->loadMissing([
            'assistants' => function ($assistants) {
                $assistants->select('assistants.id', 'assistants.name')->orderBy('assistants.name');
            },
            'orchestrator:id,name',
        ]);
        $assistantCount = (int) ($server->assistants_count ?? $server->assistants->count());

        return [
            'id' => $server->id,
            'name' => $server->name,
            'slug' => $server->slug,
            'status' => $server->status,
            'description' => $server->description,
            'orchestrator' => $server->orchestrator ? [
                'id' => $server->orchestrator->id,
                'name' => $server->orchestrator->name,
            ] : null,
            'assistant_names' => $server->assistants->pluck('name')->filter()->values()->all(),
            'assistants_count' => $assistantCount,
            'tools_count' => (int) ($server->tools_count ?? $server->tools()->count()),
            'prompts_count' => $assistantCount + ($server->orchestrator ? 2 : 0),
            'resources_count' => (int) ($server->resources_count ?? $server->resources()->count()),
        ];
    }

    public function payload(McpServer $server): array
    {
        $server->loadMissing(['assistants', 'tools.parameters', 'tools.groups', 'resources', 'orchestrator.primaryAssistant', 'orchestrator.assistants']);
        $row = $server->toArray();
        $row['mcp_url'] = url('/mcp');
        $row['oauth_authorize_url'] = url('/mcp/oauth/authorize');
        $row['oauth_token_url'] = url('/mcp/oauth/token');
        $row['scope'] = 'mcp:server:'.$server->id;
        $row['orchestrator_id'] = $server->orchestrator_id;
        $row['orchestrator'] = $server->orchestrator ? [
            'id' => $server->orchestrator->id,
            'name' => $server->orchestrator->name,
            'slug' => $server->orchestrator->slug,
        ] : null;
        $row['extra_tool_ids'] = $server->tools
            ->filter(fn ($tool) => ($tool->pivot->source ?? '') === 'extra')
            ->pluck('id')
            ->values()
            ->all();
        $row['assistant_ids'] = $server->assistants->pluck('id')->all();
        $row['prompts'] = array_map(function (array $prompt) {
            return [
                'name' => $prompt['name'],
                'description' => $prompt['description'],
                'source' => $prompt['source'],
                'assistant_id' => $prompt['assistant_id'] ?? null,
                'body' => $prompt['body'],
            ];
        }, $this->promptRecords($server));

        return $row;
    }

    /**
     * MCP prompts/list rows (name, description, arguments).
     *
     * @return array<int, array{name: string, description: string, arguments: array}>
     */
    public function mcpPromptList(?McpServer $server, ?Assistant $assistant = null): array
    {
        return array_map(fn (array $row) => [
            'name' => $row['name'],
            'description' => $row['description'],
            'arguments' => [],
        ], $this->promptRecords($server, $assistant));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPrompt(?McpServer $server, ?Assistant $assistant, string $name): ?array
    {
        foreach ($this->promptRecords($server, $assistant) as $row) {
            if ($row['name'] === $name || in_array($name, $row['aliases'] ?? [], true)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Prompt bodies also published as MCP resources so clients that skip prompts/list still see them.
     *
     * @return array<int, array{uri: string, name: string, description: string, mimeType: string}>
     */
    public function promptResources(?McpServer $server, ?Assistant $assistant = null): array
    {
        return array_map(fn (array $row) => [
            'uri' => 'richbot://prompts/'.$row['name'],
            'name' => $row['name'].' prompt',
            'description' => $row['description'],
            'mimeType' => 'text/markdown',
        ], $this->promptRecords($server, $assistant));
    }

    /**
     * @return array<int, array{name: string, description: string, source: string, assistant_id: ?int, aliases: array<int, string>, body: string}>
     */
    public function promptRecords(?McpServer $server, ?Assistant $assistant = null): array
    {
        if ($server) {
            $server->loadMissing(['assistants', 'orchestrator.primaryAssistant', 'orchestrator.assistants']);
            $rosterIds = $this->orchestratorRosterIds($server->orchestrator);
            $used = [];
            $assistantRows = [];
            foreach ($server->assistants as $row) {
                $slug = Str::slug((string) $row->name, '_') ?: 'assistant_'.$row->id;
                $fromOrch = in_array((int) $row->id, $rosterIds, true);
                $assistantRows[] = [
                    'name' => $this->uniquePromptName($slug, $used),
                    'description' => 'System prompt for '.$row->name,
                    'source' => $fromOrch ? 'orchestrator' : 'assistant',
                    'assistant_id' => (int) $row->id,
                    'aliases' => ['assistant_'.$row->id],
                    'body' => $this->assistantPromptBody($server, $row),
                ];
            }

            $out = [];
            if ($server->orchestrator) {
                $orch = $server->orchestrator;
                $orchSlug = Str::slug((string) ($orch->slug ?: $orch->name), '_') ?: 'orchestrator';
                $out[] = [
                    'name' => $this->uniquePromptName('orchestrator_'.$orchSlug, $used),
                    'description' => 'Roster and routing for '.$orch->name,
                    'source' => 'orchestrator',
                    'assistant_id' => $orch->primary_assistant_id ? (int) $orch->primary_assistant_id : null,
                    'aliases' => ['assistant_orchestrator_'.$orch->id],
                    'body' => $this->orchestratorPromptBody($server, $assistantRows),
                ];
                $out[] = [
                    'name' => $this->uniquePromptName('all_prompts', $used),
                    'description' => 'Every attached assistant system prompt',
                    'source' => 'orchestrator',
                    'assistant_id' => null,
                    'aliases' => [],
                    'body' => collect($assistantRows)->pluck('body')->filter()->implode("\n\n---\n\n"),
                ];
            }

            return array_values(array_merge($out, $assistantRows));
        }

        if ($assistant) {
            $used = [];
            $slug = Str::slug((string) $assistant->name, '_') ?: 'assistant_'.$assistant->id;

            return [[
                'name' => $this->uniquePromptName($slug, $used),
                'description' => 'System prompt for '.$assistant->name,
                'source' => 'assistant',
                'assistant_id' => (int) $assistant->id,
                'aliases' => ['assistant_'.$assistant->id],
                'body' => $this->assistantPromptBody(null, $assistant),
            ]];
        }

        return [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $assistantRows
     */
    private function orchestratorPromptBody(McpServer $server, array $assistantRows): string
    {
        $orch = $server->orchestrator;
        if (! $orch) {
            return '';
        }

        $parts = ['# '.$orch->name];
        if (filled($orch->description)) {
            $parts[] = trim((string) $orch->description);
        }

        $primary = $orch->primaryAssistant;
        if ($primary && filled($primary->system_message)) {
            $parts[] = "## Front desk\n\n".trim((string) $primary->system_message);
        }

        $nameById = collect($assistantRows)->keyBy('assistant_id');
        $lines = [];
        $orch->loadMissing('assistants');
        foreach ($orch->assistants as $row) {
            if ($row->pivot && ! $row->pivot->is_active) {
                continue;
            }
            if ((int) $row->id === (int) $orch->primary_assistant_id) {
                continue;
            }
            $label = $row->pivot->label ?: $row->name;
            $promptName = data_get($nameById->get($row->id), 'name')
                ?: (Str::slug((string) $row->name, '_') ?: 'assistant_'.$row->id);
            $bit = '- '.$label.' (prompt `'.$promptName.'`, assistant_id '.$row->id;
            if (filled($row->pivot->default_path)) {
                $bit .= ', path '.$row->pivot->default_path;
            }
            $bit .= ')';
            if (filled($row->pivot->handles)) {
                $bit .= ': '.$row->pivot->handles;
            }
            $lines[] = $bit;
        }
        if ($lines) {
            $parts[] = "## Departments\n\n".implode("\n", $lines);
            $parts[] = 'Load a department prompt by name when you need that specialist’s instructions. `all_prompts` concatenates every system prompt on this server.';
        }

        return implode("\n\n", $parts);
    }

    private function assistantPromptBody(?McpServer $server, Assistant $assistant): string
    {
        $parts = ['# '.$assistant->name];
        if ($server?->orchestrator) {
            $meta = $this->departmentMeta($server, $assistant);
            if (! empty($meta['is_primary'])) {
                $parts[] = 'Role: primary / front desk.';
            }
            if (! empty($meta['handles'])) {
                $parts[] = 'Handles: '.$meta['handles'];
            }
            if (! empty($meta['default_path'])) {
                $parts[] = 'Path: '.$meta['default_path'];
            }
        }
        $text = trim((string) ($assistant->system_message ?? ''));
        $parts[] = $text !== '' ? $text : '(No system prompt set.)';

        return implode("\n\n", $parts);
    }

    /**
     * @return array{is_primary?: bool, handles?: ?string, default_path?: ?string}
     */
    private function departmentMeta(McpServer $server, Assistant $assistant): array
    {
        $orch = $server->orchestrator;
        if (! $orch) {
            return [];
        }
        if ((int) $orch->primary_assistant_id === (int) $assistant->id) {
            return ['is_primary' => true];
        }
        $row = $orch->assistants->firstWhere('id', $assistant->id);

        return [
            'is_primary' => false,
            'handles' => $row?->pivot?->handles,
            'default_path' => $row?->pivot?->default_path,
        ];
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniquePromptName(string $desired, array &$used): string
    {
        $base = strtolower(preg_replace('/[^a-zA-Z0-9_]+/', '_', $desired) ?? '');
        $base = trim($base, '_') ?: 'prompt';
        $name = $base;
        $i = 2;
        while (isset($used[$name])) {
            $name = $base.'_'.$i;
            $i++;
        }
        $used[$name] = true;

        return $name;
    }

    public function fresh(McpServer $server): McpServer
    {
        return $server->fresh(['assistants', 'tools.parameters', 'tools.groups', 'resources', 'orchestrator.primaryAssistant', 'orchestrator.assistants']) ?? $server;
    }

    private function uniqueSlug(string $desired, ?int $exceptId = null): string
    {
        $base = Str::slug($desired) ?: 'mcp';
        $slug = $base;
        $i = 2;
        while (McpServer::query()
            ->where('slug', $slug)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists()) {
            $slug = $base.'-'.$i;
            $i++;
        }

        return $slug;
    }
}
