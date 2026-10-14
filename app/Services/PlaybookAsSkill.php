<?php

namespace App\Services;

use App\Models\AiPlaybook;
use App\Models\Skill;
use Illuminate\Support\Str;

class PlaybookAsSkill
{
    public function sync(AiPlaybook $playbook): ?Skill
    {
        $playbook->loadMissing('steps');
        if (! $playbook->user_id) {
            return null;
        }
        $skill = $playbook->skill_id ? Skill::query()->find($playbook->skill_id) : null;
        if (! $playbook->publish_as_skill) {
            if ($skill) {
                $skill->update(['status' => 'draft']);
                $skill->assistants()->detach();
            }

            return $skill;
        }

        $body = $this->flatten($playbook);
        $summary = trim((string) $playbook->description);
        if ($summary === '') {
            $summary = 'Steps from the '.$playbook->name.' playbook.';
        }
        if (! $skill) {
            $skill = Skill::query()->create([
                'user_id' => $playbook->user_id,
                'name' => $playbook->name,
                'slug' => $this->slug($playbook),
                'summary' => $summary,
                'body' => $body,
                'status' => 'active',
            ]);
            $playbook->skill_id = $skill->id;
            $playbook->save();
        } else {
            $skill->update([
                'name' => $playbook->name,
                'summary' => $summary,
                'body' => $body,
                'status' => 'active',
            ]);
        }
        $assistantIds = $playbook->steps->pluck('assistant_id')->filter()->unique()->values()->all();
        if ($assistantIds !== []) {
            $skill->assistants()->syncWithoutDetaching($assistantIds);
        }

        return $skill->fresh();
    }

    public function flatten(AiPlaybook $playbook): string
    {
        $playbook->loadMissing('steps');
        $lines = ['Follow these steps in order.'];
        if (trim((string) $playbook->description) !== '') {
            $lines[] = '';
            $lines[] = trim((string) $playbook->description);
        }
        foreach ($playbook->steps->values() as $index => $step) {
            $kind = $step->kind ?: 'do';
            $lines[] = '';
            $lines[] = ($index + 1).'. '.$step->label.' ('.$kind.')';
            $brief = trim((string) $step->brief);
            if ($brief !== '') {
                $lines[] = $brief;
            }
            $tools = array_values(array_filter((array) $step->suggested_tools));
            if ($tools !== []) {
                $lines[] = 'Suggested tools: '.implode(', ', $tools).'.';
            }
        }

        return implode("\n", $lines);
    }

    private function slug(AiPlaybook $playbook): string
    {
        $base = Str::slug($playbook->name) ?: 'playbook-'.$playbook->id;
        $slug = $base;
        $n = 2;
        while (Skill::query()->where('user_id', $playbook->user_id)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n;
            $n++;
        }

        return $slug;
    }
}
