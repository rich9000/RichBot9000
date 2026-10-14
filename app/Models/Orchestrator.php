<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Orchestrator extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'primary_assistant_id',
        'user_id',
        'is_default',
        'is_active',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function primaryAssistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class, 'primary_assistant_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assistants(): BelongsToMany
    {
        return $this->belongsToMany(Assistant::class, 'orchestrator_assistant')
            ->withPivot(['label', 'handles', 'default_path', 'sort_order', 'is_active'])
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    public function activeAssistants(): BelongsToMany
    {
        return $this->assistants()->wherePivot('is_active', true);
    }

    public function isPrimaryAssistant(?Assistant $assistant): bool
    {
        return $assistant && (int) $assistant->id === (int) $this->primary_assistant_id;
    }

    public function hasAssistant(int $assistantId): bool
    {
        if ((int) $this->primary_assistant_id === $assistantId) {
            return true;
        }

        return $this->assistants()->where('assistants.id', $assistantId)->exists();
    }
}
