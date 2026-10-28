<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A remembered key/value pair. assistant_id 0 means account-wide; otherwise only that assistant sees it.
 */
class Memory extends Model
{
    public const ACCOUNT = 0;

    protected $fillable = [
        'user_id',
        'assistant_id',
        'name',
        'value',
        'saved_by_assistant_id',
        'conversation_id',
    ];

    protected $casts = [
        'assistant_id' => 'integer',
    ];

    public function scopeVisibleTo(Builder $query, int $userId, ?int $assistantId): Builder
    {
        return $query->where('user_id', $userId)
            ->whereIn('assistant_id', array_values(array_unique([self::ACCOUNT, (int) $assistantId])));
    }

    /**
     * LIKE pattern for a search: "*" matches anything, "?" one character, the rest is literal.
     * Without wildcards it matches anywhere in the text.
     */
    public static function likePattern(string $raw): string
    {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $raw);
        $pattern = str_replace(['*', '?'], ['%', '_'], $escaped);

        return str_contains($raw, '*') || str_contains($raw, '?') ? $pattern : '%'.$pattern.'%';
    }

    /**
     * Search name, value, or both with likePattern().
     */
    public function scopeMatching(Builder $query, string $raw, string $in = 'both'): Builder
    {
        $pattern = self::likePattern($raw);

        return $query->where(function ($q) use ($in, $pattern) {
            if ($in !== 'value') {
                $q->orWhere('name', 'like', $pattern);
            }
            if ($in !== 'name') {
                $q->orWhere('value', 'like', $pattern);
            }
        });
    }

    public function label(): string
    {
        return $this->assistant_id === self::ACCOUNT ? 'account' : 'assistant';
    }
}
