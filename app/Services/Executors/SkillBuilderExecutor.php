<?php

namespace App\Services\Executors;

use App\Models\Assistant;
use App\Models\Skill;
use App\Models\SkillGroup;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SkillBuilderExecutor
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

    public function skill_search($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = $this->skillQuery()->with('groups:id,name')
            ->where(function ($inner) {
                $inner->where('status', 'active')->orWhereNull('status');
            });
        $needle = trim((string) ($arguments['query'] ?? ''));
        if ($needle !== '') {
            $query->where(function ($inner) use ($needle) {
                $inner->where('name', 'like', '%'.$needle.'%')
                    ->orWhere('summary', 'like', '%'.$needle.'%')
                    ->orWhere('body', 'like', '%'.$needle.'%');
            });
        }
        if (! empty($arguments['skill_group_id'])) {
            $groupId = (int) $arguments['skill_group_id'];
            $query->whereHas('groups', fn ($q) => $q->where('skill_groups.id', $groupId));
        }
        if (! empty($arguments['assistant_id'])) {
            $assistantId = (int) $arguments['assistant_id'];
            $query->where(function ($inner) use ($assistantId) {
                $inner->whereHas('assistants', fn ($q) => $q->where('assistants.id', $assistantId))
                    ->orWhereHas('groups.assistants', fn ($q) => $q->where('assistants.id', $assistantId));
            });
        }
        $rows = $query->orderBy('name')->limit(40)->get()->map(fn (Skill $skill) => $this->present($skill, false));

        return ['success' => true, 'data' => $rows];
    }

    public function skill_get($arguments)
    {
        $skill = $this->findSkill($arguments['skill_id'] ?? null);
        if (! $skill) {
            return ['success' => false, 'error' => 'Skill not found'];
        }

        return ['success' => true, 'data' => $this->present($skill->load('groups:id,name'), true)];
    }

    public function skill_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'body' => 'required|string',
            'summary' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $skill = Skill::create([
                'user_id' => $this->user->id,
                'name' => $arguments['name'],
                'slug' => $this->uniqueSlug($arguments['name']),
                'summary' => $arguments['summary'] ?? null,
                'body' => $arguments['body'],
                'status' => 'active',
            ]);
            if (! empty($arguments['skill_group_id'])) {
                $this->attachGroup($skill, (int) $arguments['skill_group_id']);
            }
            if (array_key_exists('tool_names', $arguments)) {
                $error = $this->syncTools($skill, $arguments['tool_names']);
                if ($error) {
                    return ['success' => false, 'error' => $error, 'data' => $this->present($skill->fresh('groups'), true)];
                }
            }
            if (array_key_exists('lend_tools_to_public', $arguments)) {
                $skill->update(['lend_tools_to_public' => (bool) $arguments['lend_tools_to_public']]);
            }

            return ['success' => true, 'data' => $this->present($skill->fresh('groups'), true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function skill_update($arguments)
    {
        $skill = $this->findSkill($arguments['skill_id'] ?? null);
        if (! $skill) {
            return ['success' => false, 'error' => 'Skill not found'];
        }
        $payload = [];
        foreach (['name', 'summary', 'body', 'status'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== null && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (isset($payload['status']) && ! in_array($payload['status'], ['active', 'draft'], true)) {
            return ['success' => false, 'error' => 'Status must be active or draft'];
        }
        if (isset($payload['name'])) {
            $payload['slug'] = $this->uniqueSlug($payload['name'], $skill->id);
        }
        if (array_key_exists('lend_tools_to_public', $arguments)) {
            $payload['lend_tools_to_public'] = (bool) $arguments['lend_tools_to_public'];
        }
        if ($payload) {
            $skill->update($payload);
        }
        if (array_key_exists('tool_names', $arguments)) {
            $error = $this->syncTools($skill, $arguments['tool_names']);
            if ($error) {
                return ['success' => false, 'error' => $error];
            }
        }

        return ['success' => true, 'data' => $this->present($skill->fresh('groups'), true)];
    }

    public function skill_group_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->groupQuery()->withCount('skills')->orderBy('name')->get()->map(function (SkillGroup $group) {
            return [
                'id' => $group->id,
                'name' => $group->name,
                'description' => $group->description,
                'skill_count' => $group->skills_count,
            ];
        });

        return ['success' => true, 'data' => $rows];
    }

    public function skill_group_get($arguments)
    {
        $group = $this->findGroup($arguments['skill_group_id'] ?? null);
        if (! $group) {
            return ['success' => false, 'error' => 'Skill group not found'];
        }
        $group->load('skills:id,name,summary,status');

        return ['success' => true, 'data' => [
            'id' => $group->id,
            'name' => $group->name,
            'description' => $group->description,
            'skills' => $group->skills->map(fn (Skill $skill) => [
                'id' => $skill->id,
                'name' => $skill->name,
                'summary' => $skill->summary,
                'status' => $skill->status,
            ])->values(),
        ]];
    }

    public function skill_group_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $group = SkillGroup::create([
            'user_id' => $this->user->id,
            'name' => $arguments['name'],
            'description' => $arguments['description'] ?? null,
        ]);

        return ['success' => true, 'data' => ['id' => $group->id, 'name' => $group->name]];
    }

    public function skill_group_update($arguments)
    {
        $group = $this->findGroup($arguments['skill_group_id'] ?? null);
        if (! $group) {
            return ['success' => false, 'error' => 'Skill group not found'];
        }
        $payload = [];
        foreach (['name', 'description'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== null) {
                $payload[$field] = $arguments[$field];
            }
        }
        if ($payload) {
            $group->update($payload);
        }

        return ['success' => true, 'data' => ['id' => $group->id, 'name' => $group->name, 'description' => $group->description]];
    }

    public function skill_attach($arguments)
    {
        $skill = $this->findSkill($arguments['skill_id'] ?? null);
        if (! $skill) {
            return ['success' => false, 'error' => 'Skill not found'];
        }
        $attached = [];
        if (! empty($arguments['assistant_id'])) {
            $assistant = $this->findAssistant((int) $arguments['assistant_id']);
            if (! $assistant) {
                return ['success' => false, 'error' => 'Assistant not found'];
            }
            $assistant->skills()->syncWithoutDetaching([$skill->id]);
            $attached[] = 'assistant '.$assistant->id;
        }
        if (! empty($arguments['skill_group_id'])) {
            $group = $this->attachGroup($skill, (int) $arguments['skill_group_id']);
            if (! $group) {
                return ['success' => false, 'error' => 'Skill group not found'];
            }
            $attached[] = 'group '.$group->id;
        }
        if (! $attached) {
            return ['success' => false, 'error' => 'Pass assistant_id or skill_group_id'];
        }

        return ['success' => true, 'data' => ['skill_id' => $skill->id, 'attached' => $attached]];
    }

    public function skill_group_assign($arguments)
    {
        $group = $this->findGroup($arguments['skill_group_id'] ?? null);
        $assistant = $this->findAssistant((int) ($arguments['assistant_id'] ?? 0));
        if (! $group || ! $assistant) {
            return ['success' => false, 'error' => 'Skill group or assistant not found'];
        }
        $assistant->skillGroups()->syncWithoutDetaching([$group->id]);

        return ['success' => true, 'data' => [
            'assistant_id' => $assistant->id,
            'skill_group_id' => $group->id,
            'skill_ids' => $group->skills()->pluck('skills.id')->all(),
        ]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'skill_search',
                'description' => 'Search skill instructions by words, group, or assistant. Returns names and summaries, not the full instructions.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'query', 'type' => 'string', 'required' => false, 'description' => 'Words to match in the name, summary, or instructions'],
                    ['name' => 'skill_group_id', 'type' => 'integer', 'required' => false, 'description' => 'Limit to one group'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Skills attached to this assistant, directly or through a group'],
                ],
            ],
            [
                'name' => 'skill_get',
                'description' => 'Fetch one skill, including the full instructions.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'skill_id', 'type' => 'integer', 'required' => true, 'description' => 'Skill id'],
                ],
            ],
            [
                'name' => 'skill_create',
                'description' => 'Make a skill. A skill is instructions for a task. Optional skill_group_id puts it in a group.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Short name'],
                    ['name' => 'summary', 'type' => 'string', 'required' => false, 'description' => 'One line so search can find it'],
                    ['name' => 'body', 'type' => 'string', 'required' => true, 'description' => 'The instructions'],
                    ['name' => 'skill_group_id', 'type' => 'integer', 'required' => false, 'description' => 'Group to add it to'],
                ],
            ],
            [
                'name' => 'skill_update',
                'description' => 'Edit a skill. Pass only the fields that change. Status is active or draft.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'skill_id', 'type' => 'integer', 'required' => true, 'description' => 'Skill id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'New name'],
                    ['name' => 'summary', 'type' => 'string', 'required' => false, 'description' => 'New summary'],
                    ['name' => 'body', 'type' => 'string', 'required' => false, 'description' => 'Replacement instructions'],
                    ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => 'active or draft'],
                ],
            ],
            [
                'name' => 'skill_group_list',
                'description' => 'List skill groups',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'skill_group_get',
                'description' => 'Get one skill group and the skills in it',
                'strict' => true,
                'parameters' => [
                    ['name' => 'skill_group_id', 'type' => 'integer', 'required' => true, 'description' => 'Group id'],
                ],
            ],
            [
                'name' => 'skill_group_create',
                'description' => 'Make a group of skills',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Group name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'What this group is for'],
                ],
            ],
            [
                'name' => 'skill_group_update',
                'description' => 'Edit a skill group name or description',
                'strict' => true,
                'parameters' => [
                    ['name' => 'skill_group_id', 'type' => 'integer', 'required' => true, 'description' => 'Group id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'New name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'New description'],
                ],
            ],
            [
                'name' => 'skill_attach',
                'description' => 'Attach a skill to an assistant, a group, or both',
                'strict' => true,
                'parameters' => [
                    ['name' => 'skill_id', 'type' => 'integer', 'required' => true, 'description' => 'Skill id'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant to give this skill'],
                    ['name' => 'skill_group_id', 'type' => 'integer', 'required' => false, 'description' => 'Group to add this skill to'],
                ],
            ],
            [
                'name' => 'skill_group_assign',
                'description' => 'Give an assistant a whole skill group',
                'strict' => true,
                'parameters' => [
                    ['name' => 'skill_group_id', 'type' => 'integer', 'required' => true, 'description' => 'Group id'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => true, 'description' => 'Assistant id'],
                ],
            ],
        ];
    }

    private function skillQuery()
    {
        $query = Skill::query();
        if (! $this->seesAll()) {
            $query->where('user_id', $this->user->id);
        }

        return $query;
    }

    private function groupQuery()
    {
        $query = SkillGroup::query();
        if (! $this->seesAll()) {
            $query->where('user_id', $this->user->id);
        }

        return $query;
    }

    /**
     * Set the tools a skill lends to assistants it is attached to.
     * Only tools this user may attach are allowed.
     */
    private function syncTools(Skill $skill, $names): ?string
    {
        if (is_string($names)) {
            $names = array_filter(array_map('trim', explode(',', $names)));
        }
        $names = array_values(array_unique(array_filter(array_map('strval', (array) $names))));
        $tools = \App\Models\Tool::query()->whereIn('name', $names)->get(['id', 'name']);
        $missing = array_values(array_diff($names, $tools->pluck('name')->all()));
        if ($missing) {
            return 'Unknown tools: '.implode(', ', $missing);
        }
        $denied = $tools->filter(fn ($tool) => ! CatalogAccess::mayAttachTool($this->user, (int) $tool->id))->pluck('name')->all();
        if ($denied) {
            return 'You cannot attach: '.implode(', ', $denied);
        }
        $skill->tools()->sync($tools->pluck('id')->all());

        return null;
    }

    private function seesAll(): bool
    {
        return $this->user && CatalogAccess::isCatalogAdmin($this->user);
    }

    private function findSkill($id): ?Skill
    {
        if (! $id || ! $this->user) {
            return null;
        }

        return $this->skillQuery()->find($id);
    }

    private function findGroup($id): ?SkillGroup
    {
        if (! $id || ! $this->user) {
            return null;
        }

        return $this->groupQuery()->find($id);
    }

    private function findAssistant(int $id): ?Assistant
    {
        if (! $id || ! $this->user) {
            return null;
        }
        $assistant = Assistant::find($id);
        if (! $assistant || ! CatalogAccess::mayUseAssistant($this->user, $assistant)) {
            return null;
        }
        if (CatalogAccess::isReadonlyAssistant($this->user, $assistant) && ! CatalogAccess::isCatalogAdmin($this->user)) {
            return null;
        }

        return $assistant;
    }

    private function attachGroup(Skill $skill, int $groupId): ?SkillGroup
    {
        $group = $this->findGroup($groupId);
        if (! $group) {
            return null;
        }
        $group->skills()->syncWithoutDetaching([$skill->id]);

        return $group;
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'skill';
        $slug = $base;
        $n = 2;
        while (Skill::query()
            ->where('user_id', $this->user->id)
            ->where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $base.'-'.$n;
            $n++;
        }

        return $slug;
    }

    private function present(Skill $skill, bool $full): array
    {
        $data = [
            'id' => $skill->id,
            'name' => $skill->name,
            'summary' => $skill->summary,
            'status' => $skill->status,
            'groups' => $skill->relationLoaded('groups')
                ? $skill->groups->map(fn (SkillGroup $group) => ['id' => $group->id, 'name' => $group->name])->values()
                : [],
        ];
        if ($full) {
            $data['body'] = $skill->body;
            $data['slug'] = $skill->slug;
            $data['tool_names'] = $skill->tools()->pluck('tools.name')->values()->all();
            $data['lend_tools_to_public'] = (bool) $skill->lend_tools_to_public;
        }

        return $data;
    }
}
