<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\ConversationPath;
use App\Models\Skill;
use App\Models\Tool;
use App\Services\Tools\CatalogAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Skills attached to an assistant (directly or through a skill group) reach the model as a
 * short index in its instructions plus the open_skill tool, in both chat and voice.
 * open_skill only opens skills attached to that assistant, whatever user the call runs as.
 */
class AssistantSkills
{
    public const TOOL = 'open_skill';

    /** Keep voice sessions under OpenAI's 128-tool cap, with room for meta tools. */
    public const MAX_TOOLS = 120;

    /** @var array<int, Collection<int, Skill>> */
    private array $cache = [];

    /**
     * @return Collection<int, Skill>
     */
    public function forAssistant(?Assistant $assistant): Collection
    {
        if (! $assistant?->id) {
            return collect();
        }
        if (isset($this->cache[$assistant->id])) {
            return $this->cache[$assistant->id];
        }

        $active = fn ($q) => $q->where(fn ($inner) => $inner->where('status', 'active')->orWhereNull('status'));
        $direct = Skill::query()
            ->whereHas('assistants', fn ($q) => $q->where('assistants.id', $assistant->id))
            ->where($active)
            ->get();
        $grouped = Skill::query()
            ->whereHas('groups.assistants', fn ($q) => $q->where('assistants.id', $assistant->id))
            ->where($active)
            ->get();

        return $this->cache[$assistant->id] = $direct->merge($grouped)->unique('id')->sortBy('name')->values();
    }

    /**
     * Tools the assistant borrows from its skills while they are attached.
     * Not stored on the assistant, so detaching a skill removes them.
     * Rules: the skill owner must be allowed to attach the tool; public-facing assistants only
     * borrow from skills marked lend_tools_to_public; the total stays under MAX_TOOLS.
     *
     * @return Collection<int, Tool>
     */
    public function lentTools(?Assistant $assistant): Collection
    {
        $skills = $this->forAssistant($assistant);
        if ($skills->isEmpty()) {
            return new \Illuminate\Database\Eloquent\Collection();
        }
        $public = $this->isPublicFacing($assistant);
        $attached = $assistant->tools()->pluck('tools.id')->map(fn ($id) => (int) $id)->all();
        $ids = [];
        foreach ($skills as $skill) {
            if ($public && ! $skill->lend_tools_to_public) {
                continue;
            }
            $owner = $skill->user;
            foreach ($skill->tools()->pluck('tools.id') as $toolId) {
                $toolId = (int) $toolId;
                if (in_array($toolId, $attached, true) || isset($ids[$toolId])) {
                    continue;
                }
                if (! $owner || ! CatalogAccess::mayAttachTool($owner, $toolId)) {
                    continue;
                }
                $ids[$toolId] = true;
            }
        }
        $room = max(0, self::MAX_TOOLS - count($attached));
        if (count($ids) > $room) {
            Log::warning('[AssistantSkills] Skill tools over the cap, extras skipped', [
                'assistant_id' => $assistant->id,
                'attached' => count($attached),
                'wanted' => count($ids),
            ]);
            $ids = array_slice($ids, 0, $room, true);
        }

        return $ids === []
            ? new \Illuminate\Database\Eloquent\Collection()
            : Tool::query()->with(['parameters', 'toolParameters'])->whereIn('id', array_keys($ids))->get();
    }

    public function lendsTool(?Assistant $assistant, ?Tool $tool): bool
    {
        return $tool !== null && $this->lentTools($assistant)->contains(fn (Tool $row) => (int) $row->id === (int) $tool->id);
    }

    /**
     * Assistants that answer an inbound phone line talk to strangers.
     * (is_public only means "shared in the catalog", so it is not used here.)
     */
    public function isPublicFacing(?Assistant $assistant): bool
    {
        if (! $assistant) {
            return false;
        }
        static $onLines = null;
        if ($onLines === null || app()->runningUnitTests()) {
            $onLines = [];
            foreach (ConversationPath::query()->get(['id', 'nodes']) as $path) {
                $json = json_encode($path->nodes);
                if (! str_contains((string) $json, '"twilioInbound"')) {
                    continue;
                }
                if (preg_match_all('/"assistant_?[iI]d":\s*"?(\d+)/', (string) $json, $m)) {
                    foreach ($m[1] as $id) {
                        $onLines[(int) $id] = true;
                    }
                }
            }
        }

        return isset($onLines[(int) $assistant->id]);
    }

    public function indexText(?Assistant $assistant): string
    {
        $skills = $this->forAssistant($assistant);
        if ($skills->isEmpty()) {
            return '';
        }
        $lines = ['Skills: how-to guides for jobs you do. Before you do one of these jobs, call '.self::TOOL.' with its id and follow it.'];
        foreach ($skills as $skill) {
            $summary = trim((string) $skill->summary);
            $lines[] = '- '.$skill->name.' (id '.$skill->id.')'.($summary !== '' ? ': '.$summary : '');
        }

        return implode("\n", $lines);
    }

    public function isTool(?string $name): bool
    {
        return $name === self::TOOL;
    }

    /**
     * @return array<string, mixed>
     */
    public function open(?Assistant $assistant, $skillId): array
    {
        $skill = $this->forAssistant($assistant)->firstWhere('id', (int) $skillId);
        if (! $skill) {
            return ['success' => false, 'error' => 'That skill is not attached to you. Use an id from your skill list.'];
        }

        return [
            'success' => true,
            'data' => [
                'id' => $skill->id,
                'name' => $skill->name,
                'summary' => $skill->summary,
                'body' => $skill->body,
            ],
        ];
    }

    /**
     * Chat-completions tool schema, or null when the assistant has no skills.
     *
     * @return array<string, mixed>|null
     */
    public function chatTool(?Assistant $assistant): ?array
    {
        if ($this->forAssistant($assistant)->isEmpty()) {
            return null;
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => self::TOOL,
                'description' => 'Open one of your skills (a how-to guide) by id and follow it.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['skill_id' => ['type' => 'integer', 'description' => 'Skill id from your skill list']],
                    'required' => ['skill_id'],
                ],
            ],
        ];
    }

    /**
     * Realtime (voice) tool schema, or null when the assistant has no skills.
     *
     * @return array<string, mixed>|null
     */
    public function realtimeTool(?Assistant $assistant): ?array
    {
        $tool = $this->chatTool($assistant);

        return $tool ? ['type' => 'function'] + $tool['function'] : null;
    }
}
