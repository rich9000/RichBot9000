<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpServerResource extends Model
{
    protected $fillable = [
        'mcp_server_id',
        'kind',
        'name',
        'description',
        'uri',
        'mime',
        'page_note_id',
        'media_id',
        'document_id',
        'tool_id',
        'url',
        'body',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(McpServer::class, 'mcp_server_id');
    }

    public function pageNote(): BelongsTo
    {
        return $this->belongsTo(PageNote::class);
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(Tool::class);
    }

    public function publicUri(): string
    {
        if ($this->uri) {
            return $this->uri;
        }

        return 'richbot://servers/'.$this->mcp_server_id.'/resources/'.$this->id;
    }
}
