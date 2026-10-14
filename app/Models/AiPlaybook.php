<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiPlaybook extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'match_hints',
        'slot_schema',
        'is_system',
        'is_active',
        'publish_as_skill',
        'enforce_tools',
        'grant_tools',
        'skill_id',
        'user_id',
    ];

    protected $casts = [
        'match_hints' => 'array',
        'slot_schema' => 'array',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
        'publish_as_skill' => 'boolean',
        'enforce_tools' => 'boolean',
        'grant_tools' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AiPlaybookStep::class)->orderBy('position');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(AiJob::class);
    }
}
