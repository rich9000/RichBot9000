<?php

namespace App\Services\Executors;

use App\Models\Project;
use App\Models\Task;
use Exception;
use Illuminate\Support\Facades\Validator;

class ProjectBuilderExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function project_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->visibleQuery()->withCount('tasks')->orderByDesc('id')->get()
            ->map(fn (Project $row) => $this->present($row, false));

        return ['success' => true, 'data' => $rows];
    }

    public function project_get($arguments)
    {
        $project = $this->findOwned($arguments['project_id'] ?? null);
        if (! $project) {
            return ['success' => false, 'error' => 'Project not found'];
        }

        return ['success' => true, 'data' => $this->present($project, true)];
    }

    public function project_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $project = Project::create([
                'user_id' => $this->user->id,
                'name' => $arguments['name'],
                'description' => $arguments['description'] ?? null,
            ]);

            return ['success' => true, 'data' => $this->present($project->fresh(), true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function project_update($arguments)
    {
        $project = $this->findOwned($arguments['project_id'] ?? null);
        if (! $project) {
            return ['success' => false, 'error' => 'Project not found'];
        }
        $payload = [];
        foreach (['name', 'description'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if ($payload) {
            $project->update($payload);
        }

        return ['success' => true, 'data' => $this->present($project->fresh(['tasks']), true)];
    }

    public function project_delete($arguments)
    {
        $project = $this->findOwned($arguments['project_id'] ?? null);
        if (! $project) {
            return ['success' => false, 'error' => 'Project not found'];
        }
        $id = $project->id;
        $project->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function project_task_create($arguments)
    {
        $project = $this->findOwned($arguments['project_id'] ?? null);
        if (! $project) {
            return ['success' => false, 'error' => 'Project not found'];
        }
        $validator = Validator::make($arguments, [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|string|in:open,done',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $order = ((int) $project->tasks()->max('order')) + 1;
        $task = Task::create([
            'title' => $arguments['title'],
            'description' => $arguments['description'] ?? null,
            'user_id' => $this->user->id,
            'project_id' => $project->id,
            'order' => $order,
            'status' => $arguments['status'] ?? 'open',
        ]);

        return ['success' => true, 'data' => $this->presentTask($task)];
    }

    public function project_task_update($arguments)
    {
        $task = $this->findTask($arguments['task_id'] ?? null);
        if (! $task) {
            return ['success' => false, 'error' => 'Task not found'];
        }
        $payload = [];
        foreach (['title', 'description', 'status'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (array_key_exists('order', $arguments) && $arguments['order'] !== '') {
            $payload['order'] = (int) $arguments['order'];
        }
        if ($payload) {
            $task->update($payload);
        }

        return ['success' => true, 'data' => $this->presentTask($task->fresh())];
    }

    public function project_task_delete($arguments)
    {
        $task = $this->findTask($arguments['task_id'] ?? null);
        if (! $task) {
            return ['success' => false, 'error' => 'Task not found'];
        }
        $id = $task->id;
        $task->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'project_list',
                'description' => 'List this user\'s projects',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'project_get',
                'description' => 'Get one project and its tasks',
                'strict' => true,
                'parameters' => [
                    ['name' => 'project_id', 'type' => 'integer', 'required' => true, 'description' => 'Project id'],
                ],
            ],
            [
                'name' => 'project_create',
                'description' => 'Create a project for this user. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Project name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'What this project is for'],
                ],
            ],
            [
                'name' => 'project_update',
                'description' => 'Update a project this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'project_id', 'type' => 'integer', 'required' => true, 'description' => 'Project id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Project name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Description'],
                ],
            ],
            [
                'name' => 'project_delete',
                'description' => 'Delete a project this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'project_id', 'type' => 'integer', 'required' => true, 'description' => 'Project id'],
                ],
            ],
            [
                'name' => 'project_task_create',
                'description' => 'Add a task to a project',
                'strict' => true,
                'parameters' => [
                    ['name' => 'project_id', 'type' => 'integer', 'required' => true, 'description' => 'Project id'],
                    ['name' => 'title', 'type' => 'string', 'required' => true, 'description' => 'Task title'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Task notes'],
                    ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => 'open or done'],
                ],
            ],
            [
                'name' => 'project_task_update',
                'description' => 'Update a task on a project this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'task_id', 'type' => 'integer', 'required' => true, 'description' => 'Task id'],
                    ['name' => 'title', 'type' => 'string', 'required' => false, 'description' => 'Task title'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Task notes'],
                    ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => 'open or done'],
                ],
            ],
            [
                'name' => 'project_task_delete',
                'description' => 'Delete a task from a project this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'task_id', 'type' => 'integer', 'required' => true, 'description' => 'Task id'],
                ],
            ],
        ];
    }

    private function visibleQuery()
    {
        return Project::query()->where(function ($q) {
            $q->where('user_id', $this->user->id)->orWhereNull('user_id');
        });
    }

    private function findOwned($id): ?Project
    {
        if (! $id || ! $this->user) {
            return null;
        }

        return $this->visibleQuery()->with('tasks')->find($id);
    }

    private function findTask($id): ?Task
    {
        if (! $id || ! $this->user) {
            return null;
        }
        $task = Task::query()->with('project')->find($id);
        if (! $task || ! $task->project) {
            return null;
        }
        $owned = (int) $task->project->user_id === (int) $this->user->id || $task->project->user_id === null;

        return $owned ? $task : null;
    }

    private function present(Project $project, bool $full): array
    {
        $row = [
            'id' => $project->id,
            'name' => $project->name,
            'description' => $project->description,
            'task_count' => $project->tasks_count ?? $project->tasks->count(),
        ];
        if ($full) {
            $row['tasks'] = $project->tasks->map(fn (Task $task) => $this->presentTask($task))->values()->all();
        }

        return $row;
    }

    private function presentTask(Task $task): array
    {
        return [
            'id' => $task->id,
            'project_id' => $task->project_id,
            'title' => $task->title,
            'description' => $task->description,
            'status' => $task->status ?: 'open',
            'order' => $task->order,
        ];
    }
}
