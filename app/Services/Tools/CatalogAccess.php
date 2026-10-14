<?php

namespace App\Services\Tools;

use App\Models\Assistant;
use App\Models\McpServer;
use App\Models\Orchestrator;
use App\Models\Document;
use App\Models\PageNote;
use App\Models\Tool;
use App\Models\ToolGroup;
use App\Models\User;
use Illuminate\Support\Collection;

class CatalogAccess
{
    public static function isCatalogAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->hasRole(['admin', 'system', 'tools_admin', 'super_admin']);
    }

    public static function accessibleToolIds(User $user): Collection
    {
        $user->loadMissing('toolGroups.tools');

        return $user->toolGroups
            ->flatMap(fn (ToolGroup $group) => $group->tools)
            ->pluck('id')
            ->unique()
            ->values();
    }

    public static function accessibleTools(User $user)
    {
        $ids = self::accessibleToolIds($user);
        if ($ids->isEmpty()) {
            return Tool::query()->whereRaw('1 = 0')->with('parameters', 'groups');
        }

        return Tool::query()->with(['parameters', 'groups'])->whereIn('id', $ids)->orderBy('name');
    }

    public static function mayAttachTool(User $user, int $toolId): bool
    {
        if (self::isCatalogAdmin($user)) {
            return true;
        }

        return self::accessibleToolIds($user)->contains((int) $toolId);
    }

    public static function mayInvokeTool(User $user, Tool $tool): bool
    {
        if (self::mayAttachTool($user, (int) $tool->id)) {
            return true;
        }

        return Assistant::query()
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->orWhere('is_public', true)
                    ->orWhereHas('assignedUsers', fn ($q) => $q->where('users.id', $user->id));
            })
            ->whereHas('tools', fn ($query) => $query->where('tools.id', $tool->id))
            ->exists();
    }

    public static function mayUseAssistant(User $user, Assistant $assistant): bool
    {
        if (self::isCatalogAdmin($user)) {
            return true;
        }

        if ((int) $assistant->user_id === (int) $user->id) {
            return true;
        }

        if ($assistant->is_public) {
            return true;
        }

        return $assistant->assignedUsers()->where('users.id', $user->id)->exists();
    }

    public static function isReadonlyAssistant(User $user, Assistant $assistant): bool
    {
        return (int) $assistant->user_id !== (int) $user->id;
    }

    public static function usableAssistantsQuery(User $user)
    {
        $query = Assistant::query()
            ->with(['tools.parameters', 'tools.groups', 'model', 'assignedUsers']);

        if (self::isCatalogAdmin($user)) {
            return $query->orderBy('name');
        }

        return $query
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhere('is_public', true)
                    ->orWhereHas('assignedUsers', fn ($u) => $u->where('users.id', $user->id));
            })
            ->orderBy('name');
    }

    /**
     * id, name, and tool names for dropdowns. Skips system messages, parameters, and assigned users.
     */
    public static function pickerAssistants(User $user)
    {
        $query = self::usableAssistantsQuery($user);
        $query->setEagerLoads([
            'tools' => function ($tools) {
                $tools->select('tools.id', 'tools.name');
            },
        ]);

        return $query
            ->get(['assistants.id', 'assistants.name', 'assistants.user_id', 'assistants.is_public'])
            ->unique('id')
            ->values()
            ->map(function (Assistant $assistant) use ($user) {
                return [
                    'id' => $assistant->id,
                    'name' => $assistant->name,
                    'readonly' => self::isReadonlyAssistant($user, $assistant),
                    'owned' => (int) $assistant->user_id === (int) $user->id,
                    'tools' => $assistant->tools->map(fn ($tool) => [
                        'id' => $tool->id,
                        'name' => $tool->name,
                    ])->values(),
                ];
            });
    }

    public static function mayAttachOrchestrator(User $user, Orchestrator $orchestrator): bool
    {
        if (! $orchestrator->is_active) {
            return false;
        }
        if (self::isCatalogAdmin($user)) {
            return true;
        }
        if ($orchestrator->user_id && (int) $orchestrator->user_id === (int) $user->id) {
            return true;
        }
        $primary = $orchestrator->primaryAssistant;
        if (! $primary && $orchestrator->primary_assistant_id) {
            $primary = Assistant::find($orchestrator->primary_assistant_id);
        }

        return $primary ? self::mayUseAssistant($user, $primary) : false;
    }

    public static function mayManageMcpServer(User $user, McpServer $server): bool
    {
        if (self::isCatalogAdmin($user)) {
            return true;
        }

        return (int) $server->user_id === (int) $user->id;
    }

    public static function mayUseMcpServer(User $user, McpServer $server): bool
    {
        return self::mayManageMcpServer($user, $server);
    }

    public static function mayAttachPageNote(User $user, int $pageNoteId): bool
    {
        if (self::isCatalogAdmin($user)) {
            return true;
        }

        return PageNote::query()
            ->where('id', $pageNoteId)
            ->where('user_id', $user->id)
            ->exists();
    }

    public static function mayAttachDocument(User $user, int $documentId): bool
    {
        if (self::isCatalogAdmin($user)) {
            return true;
        }

        return Document::query()
            ->where('id', $documentId)
            ->where('user_id', $user->id)
            ->exists();
    }
}
