<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Support\Str;

class PlaybookSkill
{
    public const NAME = 'Cancel a playbook run';

    public const BODY = "Call run_playbook when you want this procedure. Leave assistant_id empty to do the steps yourself. Pass assistant_id to start it on that assistant, or pass your own id for a copy, then call job_status with job_id.\nCall job_cancel when the caller stops the procedure or it is the wrong one. Reading this skill does not cancel a job.";

    public function ensure(User $user, Assistant $assistant): Skill
    {
        $skill = Skill::query()->where('user_id', $user->id)->where('name', self::NAME)->first();
        if (! $skill) {
            $skill = Skill::create([
                'user_id' => $user->id,
                'name' => self::NAME,
                'slug' => $this->slug($user),
                'summary' => 'Start a playbook, or cancel one that is the wrong procedure.',
                'body' => self::BODY,
                'status' => 'active',
            ]);
        } else {
            $skill->update([
                'summary' => 'Start a playbook, or cancel one that is the wrong procedure.',
                'body' => self::BODY,
                'status' => 'active',
            ]);
        }
        $assistant->skills()->syncWithoutDetaching([$skill->id]);

        return $skill;
    }

    private function slug(User $user): string
    {
        $base = Str::slug(self::NAME) ?: 'cancel-a-playbook-run';
        $slug = $base;
        $n = 2;
        while (Skill::query()->where('user_id', $user->id)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n;
            $n++;
        }

        return $slug;
    }
}
