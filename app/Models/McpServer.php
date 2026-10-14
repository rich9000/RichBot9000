<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class McpServer extends Model
{
    protected $fillable = [
        'user_id',
        'orchestrator_id',
        'name',
        'slug',
        'description',
        'status',
        'expose_tools',
        'expose_prompts',
        'expose_resources',
    ];

    protected $casts = [
        'expose_tools' => 'boolean',
        'expose_prompts' => 'boolean',
        'expose_resources' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orchestrator(): BelongsTo
    {
        return $this->belongsTo(Orchestrator::class);
    }

    public function assistants(): BelongsToMany
    {
        return $this->belongsToMany(Assistant::class, 'mcp_server_assistant')
            ->withTimestamps();
    }

    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(Tool::class, 'mcp_server_tool')
            ->withPivot(['source', 'assistant_id'])
            ->withTimestamps();
    }

    public function resources(): HasMany
    {
        return $this->hasMany(McpServerResource::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
