<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class McpConnection extends Model
{
    protected $fillable = [
        'scope',
        'user_id',
        'name',
        'server_url',
        'auth_type',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'oauth_authorize_url',
        'oauth_token_url',
        'oauth_client_id',
        'oauth_client_secret',
        'oauth_scopes',
        'status',
        'last_synced_at',
        'last_error',
        'tool_group_id',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
        'oauth_client_secret',
    ];

    protected $casts = [
        'token_expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function toolGroup(): BelongsTo
    {
        return $this->belongsTo(ToolGroup::class);
    }

    public function tools(): HasMany
    {
        return $this->hasMany(Tool::class);
    }
}
