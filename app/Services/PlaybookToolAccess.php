<?php

namespace App\Services;

use App\Models\AiJob;
use App\Models\AiJobStep;
use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Tool;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use Illuminate\Database\Eloquent\Collection;

class PlaybookToolAccess
{
    /**
     * @return array{ok:bool,missing:array<int,string>}
     */
    public function prepare(User $user, AiJob $job, AiJobStep $step): array
    {
        $playbook = $job->playbook ?: ($job->ai_playbook_id ? AiPlaybook::query()->find($job->ai_playbook_id) : null);
        if (! $playbook || (! $playbook->enforce_tools && ! $playbook->grant_tools)) {
            return ['ok' => true, 'missing' => []];
        }
        $names = $this->suggestedNames($playbook, $step);
        if ($names === []) {
            return ['ok' => true, 'missing' => []];
        }
        $assistant = $step->assistant_id ? Assistant::query()->find($step->assistant_id) : null;
        if (! $assistant) {
            return $playbook->enforce_tools
                ? ['ok' => false, 'missing' => $names]
                : ['ok' => true, 'missing' => []];
        }
        if ($playbook->grant_tools) {
            $this->grant($user, $job, $assistant, $names);
        }
        if (! $playbook->enforce_tools) {
            return ['ok' => true, 'missing' => []];
        }
        $have = $assistant->tools()->pluck('name')
            ->merge($this->grantedTools($job->fresh(), $assistant)->pluck('name'))
            ->map(fn ($name) => strtolower((string) $name))
            ->all();
        $missing = array_values(array_filter($names, fn (string $name) => ! in_array(strtolower($name), $have, true)));

        return ['ok' => $missing === [], 'missing' => $missing];
    }

    public function release(AiJob $job): void
    {
        $result = is_array($job->result) ? $job->result : [];
        $rows = is_array($result['granted_tools'] ?? null) ? $result['granted_tools'] : [];
        foreach ($rows as $row) {
            if (! empty($row['scoped'])) {
                continue;
            }
            // Grants made before tools were scoped to the job were attached to the assistant.
            $assistant = Assistant::query()->find($row['assistant_id'] ?? 0);
            $toolId = (int) ($row['tool_id'] ?? 0);
            if ($assistant && $toolId) {
                $assistant->tools()->detach($toolId);
            }
        }
        if ($rows !== []) {
            unset($result['granted_tools']);
            $job->result = $result;
            $job->save();
        }
    }

    /**
     * @param  array<int, string>  $names
     */
    private function grant(User $user, AiJob $job, Assistant $assistant, array $names): void
    {
        $tools = Tool::query()->whereIn('name', $names)->get();
        $have = $assistant->tools()->pluck('tools.id')->map(fn ($id) => (int) $id)->all();
        $result = is_array($job->result) ? $job->result : [];
        $granted = is_array($result['granted_tools'] ?? null) ? $result['granted_tools'] : [];
        $changed = false;
        foreach ($granted as $row) {
            if ((int) ($row['assistant_id'] ?? 0) === (int) $assistant->id) {
                $have[] = (int) ($row['tool_id'] ?? 0);
            }
        }
        foreach ($tools as $tool) {
            if (in_array((int) $tool->id, $have, true)) {
                continue;
            }
            if (! CatalogAccess::mayAttachTool($user, (int) $tool->id)) {
                continue;
            }
            // Scoped to this job's conversation. The assistant itself is not changed,
            // so other conversations on the same assistant never see the tool.
            $granted[] = ['assistant_id' => $assistant->id, 'tool_id' => (int) $tool->id, 'scoped' => true];
            $have[] = (int) $tool->id;
            $changed = true;
        }
        if ($changed) {
            $result['granted_tools'] = $granted;
            $job->result = $result;
            $job->save();
        }
    }

    /**
     * Tools this conversation's open job lent to the assistant.
     *
     * @return Collection<int, Tool>
     */
    public function scopedTools(?Conversation $conversation, ?Assistant $assistant): Collection
    {
        if (! $conversation || ! $assistant) {
            return new Collection();
        }
        $job = app(AiJobService::class)->forConversation($conversation);
        if (! $job || ! $job->isOpen()) {
            return new Collection();
        }

        return $this->grantedTools($job, $assistant);
    }

    public function isScopedTool(?Conversation $conversation, ?Assistant $assistant, ?Tool $tool): bool
    {
        if (! $tool) {
            return false;
        }

        return $this->scopedTools($conversation, $assistant)->contains(fn (Tool $row) => (int) $row->id === (int) $tool->id);
    }

    /**
     * @return Collection<int, Tool>
     */
    private function grantedTools(AiJob $job, Assistant $assistant): Collection
    {
        $result = is_array($job->result) ? $job->result : [];
        $rows = is_array($result['granted_tools'] ?? null) ? $result['granted_tools'] : [];
        $ids = [];
        foreach ($rows as $row) {
            if (! empty($row['scoped']) && (int) ($row['assistant_id'] ?? 0) === (int) $assistant->id) {
                $ids[] = (int) ($row['tool_id'] ?? 0);
            }
        }
        if ($ids === []) {
            return new Collection();
        }
        $attached = $assistant->tools()->pluck('tools.id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_diff(array_unique($ids), $attached));

        return $ids === []
            ? new Collection()
            : Tool::query()->with(['parameters', 'toolParameters'])->whereIn('id', $ids)->get();
    }

    /**
     * @return array<int, string>
     */
    private function suggestedNames(AiPlaybook $playbook, AiJobStep $step): array
    {
        $source = AiPlaybookStep::query()
            ->where('ai_playbook_id', $playbook->id)
            ->where('position', $step->position)
            ->first();
        $names = array_values(array_filter(array_map(
            fn ($name) => trim((string) $name),
            (array) ($source?->suggested_tools ?? [])
        )));

        return array_values(array_unique($names));
    }
}
