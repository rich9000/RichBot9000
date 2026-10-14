<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tool extends Model
{
    protected $fillable = [
        'name',
        'description',
        'strict',
        'method',
        'summary',
        'operation_id',
        'responses',
        'source',
        'executor_class',
        'executor_method',
        'mcp_connection_id',
        'remote_name',
        'requires_approval',
    ];

    protected $casts = [

        'responses' => 'array',
        'strict' => 'boolean',
        'requires_approval' => 'boolean',
    ];

// Relationship with Tools (many-to-many relationship)
    public function assistants()
    {
        return $this->belongsToMany(Assistant::class, 'assistant_tool')
            ->withPivot('requires_approval');
    }

    public function ollamaParameters()
    {
        return $this->hasMany(Parameter::class);
    }

    public function toolParameters()
    {
        return $this->hasMany(Parameter::class);
    }

    public function parameters()
    {
        return $this->hasMany(Parameter::class);
    }

    /**
     * Parameter rows from the parameters table.
     * Do not use $this->parameters: tools.parameters is also a JSON column and shadows the relation with null.
     */
    public function parameterRows()
    {
        if (array_key_exists('parameters', $this->relations)) {
            return collect($this->relations['parameters'] ?? []);
        }

        return $this->parameters()->get();
    }

    /**
     * Get the logs for the tool.
     */
    public function logs()
    {
        return $this->hasMany(ToolLog::class);
    }

    public function stageTools()
    {
        return $this->hasMany(StageTool::class);

    }

    public function groups()
    {
        return $this->belongsToMany(ToolGroup::class, 'tool_tool_group');
    }

    public function mcpConnection()
    {
        return $this->belongsTo(McpConnection::class);
    }

}
