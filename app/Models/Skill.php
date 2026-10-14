<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Skill extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'slug',
        'summary',
        'body',
        'status',
        'lend_tools_to_public',
    ];

    protected $casts = [
        'lend_tools_to_public' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(SkillGroup::class, 'skill_group_skill')->withTimestamps();
    }

    public function assistants(): BelongsToMany
    {
        return $this->belongsToMany(Assistant::class, 'assistant_skill')->withTimestamps();
    }

    /**
     * Tools an assistant gets while this skill is attached (see AssistantSkills::lentTools).
     */
    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(Tool::class, 'skill_tool')->withTimestamps();
    }
}
