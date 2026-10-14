<?php

namespace App\Console\Commands;

use App\Models\McpServer;
use App\Models\Parameter;
use App\Models\Project;
use App\Models\Tool;
use App\Models\User;
use App\Services\Tools\McpServerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SeedCursorTaskMcp extends Command
{
    protected $signature = 'mcp:seed-cursor-tasks {--no-mint : Do not mint a new bearer token}';

    protected $description = 'Create the Cursor user, richbot9000.com project, and task-only MCP server';

    public function handle(McpServerService $servers): int
    {
        $user = User::query()->where('email', 'cursor@richbot9000.com')->first();
        if (! $user) {
            $attrs = [
                'name' => 'Cursor',
                'email' => 'cursor@richbot9000.com',
                'password' => Str::password(32),
                'email_verified_at' => now(),
            ];
            if (Schema::hasColumn('users', 'username')) {
                $attrs['username'] = 'cursor';
            }
            $user = User::create($attrs);
            $this->info('Created Cursor user '.$user->id);
        }

        $project = Project::query()->where('name', 'richbot9000.com')->first();
        if (! $project) {
            $project = Project::create([
                'user_id' => $user->id,
                'name' => 'richbot9000.com',
                'description' => 'Tasks for the richbot9000.com codebase. Assign them to the Cursor user.',
            ]);
            $this->info('Created project '.$project->id);
        } elseif (! $project->user_id) {
            $project->user_id = $user->id;
            $project->save();
        }

        $toolIds = [];
        foreach ($this->toolDefinitions() as $name => $def) {
            $tool = Tool::query()->where('name', $name)->first();
            if (! $tool) {
                $tool = Tool::create([
                    'name' => $name,
                    'description' => $def['description'],
                    'strict' => true,
                    'executor_class' => \App\Services\ToolExecutor::class,
                    'executor_method' => $name,
                    'requires_approval' => false,
                ]);
                $this->info('Created tool '.$name);
            } else {
                $tool->description = $def['description'];
                $tool->executor_class = \App\Services\ToolExecutor::class;
                $tool->executor_method = $name;
                $tool->save();
            }
            foreach ($def['parameters'] as $param) {
                Parameter::query()->firstOrCreate(
                    ['tool_id' => $tool->id, 'name' => $param['name']],
                    [
                        'type' => $param['type'],
                        'description' => $param['description'],
                        'required' => $param['required'],
                    ]
                );
            }
            $toolIds[] = $tool->id;
        }

        $server = McpServer::query()->where('slug', 'cursor-tasks')->first();
        if (! $server) {
            $server = $servers->create($user, [
                'name' => 'Cursor Tasks',
                'slug' => 'cursor-tasks',
                'description' => 'Task list for the Cursor IDE. Grok files tasks. Cursor completes them.',
                'status' => 'active',
                'expose_tools' => true,
                'expose_prompts' => false,
                'expose_resources' => false,
                'assistant_ids' => [],
                'extra_tool_ids' => [],
            ]);
            $this->info('Created MCP server '.$server->id);
        }

        $rows = [];
        foreach ($toolIds as $id) {
            $rows[$id] = ['source' => 'extra', 'assistant_id' => null];
        }
        $server->tools()->sync($rows);

        $payload = [
            'mcpServers' => [
                'cursor-tasks' => [
                    'url' => url('/mcp/cursor-tasks'),
                    'headers' => [
                        'Authorization' => 'Bearer YOUR_TOKEN',
                    ],
                ],
            ],
            'cursor_user_id' => $user->id,
            'project_id' => $project->id,
            'project_name' => $project->name,
        ];

        if (! $this->option('no-mint')) {
            $minted = $servers->mintToken($user, $server, 'cursor-tasks');
            $payload['mcpServers']['cursor-tasks']['headers']['Authorization'] = 'Bearer '.$minted['token'];
        }

        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{description: string, parameters: array<int, array{name: string, type: string, description: string, required: bool}>}>
     */
    private function toolDefinitions(): array
    {
        return [
            'list_projects' => [
                'description' => 'List projects',
                'parameters' => [],
            ],
            'list_tasks' => [
                'description' => 'List tasks. Filters: project_id, assigned_user_id, user_id (creator), status, q. Supports limit, offset, total, compact, and include_deleted.',
                'parameters' => [
                    ['name' => 'project_id', 'type' => 'integer', 'description' => 'Filter by project id', 'required' => false],
                    ['name' => 'assigned_user_id', 'type' => 'integer', 'description' => 'Filter by assigned user id', 'required' => false],
                    ['name' => 'user_id', 'type' => 'integer', 'description' => 'Filter by creator user id', 'required' => false],
                    ['name' => 'creator_user_id', 'type' => 'integer', 'description' => 'Filter by creator user id', 'required' => false],
                    ['name' => 'status', 'type' => 'string', 'description' => 'Filter by status, such as open or done', 'required' => false],
                    ['name' => 'q', 'type' => 'string', 'description' => 'Search title and description', 'required' => false],
                    ['name' => 'limit', 'type' => 'integer', 'description' => 'Page size, max 200', 'required' => false],
                    ['name' => 'offset', 'type' => 'integer', 'description' => 'Number of tasks to skip', 'required' => false],
                    ['name' => 'compact', 'type' => 'boolean', 'description' => 'Return id, title, status, project_id, user_id, order, updated_at only', 'required' => false],
                    ['name' => 'include_deleted', 'type' => 'boolean', 'description' => 'Include soft-deleted tasks', 'required' => false],
                ],
            ],
            'get_task' => [
                'description' => 'Return one task, including its description',
                'parameters' => [
                    ['name' => 'task_id', 'type' => 'integer', 'description' => 'Task id', 'required' => true],
                ],
            ],
            'append_note' => [
                'description' => 'Append text to the end of a task description without replacing it',
                'parameters' => [
                    ['name' => 'task_id', 'type' => 'integer', 'description' => 'Task id', 'required' => true],
                    ['name' => 'note', 'type' => 'string', 'description' => 'Text to add at the end', 'required' => true],
                ],
            ],
            'create_task' => [
                'description' => 'Create a task and optionally assign it',
                'parameters' => [
                    ['name' => 'title', 'type' => 'string', 'description' => 'Task title', 'required' => true],
                    ['name' => 'description', 'type' => 'string', 'description' => 'Task description', 'required' => false],
                    ['name' => 'project_id', 'type' => 'integer', 'description' => 'Project id', 'required' => false],
                    ['name' => 'order', 'type' => 'integer', 'description' => 'Sort order', 'required' => false],
                    ['name' => 'assigned_user_id', 'type' => 'integer', 'description' => 'User id to assign', 'required' => false],
                ],
            ],
            'update_task' => [
                'description' => 'Update a task, including status',
                'parameters' => [
                    ['name' => 'task_id', 'type' => 'integer', 'description' => 'Task id', 'required' => true],
                    ['name' => 'title', 'type' => 'string', 'description' => 'New title', 'required' => false],
                    ['name' => 'description', 'type' => 'string', 'description' => 'New description', 'required' => false],
                    ['name' => 'project_id', 'type' => 'integer', 'description' => 'New project id', 'required' => false],
                    ['name' => 'order', 'type' => 'integer', 'description' => 'New sort order', 'required' => false],
                    ['name' => 'status', 'type' => 'string', 'description' => 'open or done', 'required' => false],
                    ['name' => 'assigned_user_id', 'type' => 'integer', 'description' => 'User id to assign. Null is rejected.', 'required' => false],
                    ['name' => 'task_data', 'type' => 'object', 'description' => 'Optional nested fields. Top-level fields win.', 'required' => false],
                ],
            ],
            'assign_user_to_task' => [
                'description' => 'Assign a user to a task',
                'parameters' => [
                    ['name' => 'task_id', 'type' => 'integer', 'description' => 'Task id', 'required' => true],
                    ['name' => 'user_id', 'type' => 'integer', 'description' => 'User id to assign', 'required' => true],
                ],
            ],
        ];
    }
}
