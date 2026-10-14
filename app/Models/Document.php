<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends Model
{
    use SoftDeletes;

    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_TOOL = 'tool';

    protected $fillable = [
        'user_id',
        'name',
        'description',
        'source',
        'tool_id',
        'file_path',
        'original_name',
        'mime',
        'file_size',
        'extracted_text',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'file_size' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(Tool::class);
    }

    public function storagePath(): ?string
    {
        $path = (string) $this->file_path;
        if ($path === '') {
            return null;
        }
        foreach ([storage_path('app/public/'.$path), storage_path('app/'.$path), $path] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(bool $withText = false): array
    {
        $out = [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user_name' => $this->user?->name,
            'name' => $this->name,
            'description' => $this->description,
            'source' => $this->source,
            'tool_id' => $this->tool_id,
            'tool_name' => $this->tool?->name,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'file_size' => $this->file_size,
            'is_active' => $this->is_active,
            'created_at' => optional($this->created_at)?->toIso8601String(),
            'updated_at' => optional($this->updated_at)?->toIso8601String(),
        ];
        if ($withText) {
            $out['extracted_text'] = $this->extracted_text;
        } else {
            $out['has_text'] = filled($this->extracted_text);
        }

        return $out;
    }
}
