<?php

namespace App\Services\Executors;

use App\Models\Script;
use App\Services\ScriptService;
use Exception;
use Illuminate\Support\Facades\Validator;

class ScriptBuilderExecutor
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

    public function script_list($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $rows = Script::query()->orderByDesc('id')->limit(80)->get()
            ->map(fn (Script $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function script_get($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $row = Script::query()->find($arguments['script_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Script not found'];
        }

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function script_create($arguments)
    {
        if (! $this->admin() || ! $this->user) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'type' => 'nullable|string|max:255',
            'path' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $row = Script::create([
                'user_id' => $this->user->id,
                'name' => $arguments['name'],
                'type' => $arguments['type'] ?? 'php',
                'path' => $arguments['path'],
                'description' => $arguments['description'] ?? null,
                'is_active' => true,
            ]);

            return ['success' => true, 'data' => $this->present($row, true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function script_update($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $row = Script::query()->find($arguments['script_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Script not found'];
        }
        $payload = [];
        foreach (['name', 'type', 'path', 'description'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (array_key_exists('is_active', $arguments) && $arguments['is_active'] !== '') {
            $payload['is_active'] = filter_var($arguments['is_active'], FILTER_VALIDATE_BOOLEAN);
        }
        if ($payload) {
            $row->update($payload);
        }

        return ['success' => true, 'data' => $this->present($row->fresh(), true)];
    }

    public function script_execute($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $row = Script::query()->find($arguments['script_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Script not found'];
        }
        try {
            $ok = app(ScriptService::class)->execute($row);

            return ['success' => true, 'data' => ['id' => $row->id, 'executed' => (bool) $ok]];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'script_list',
                'description' => 'List scripts',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'script_get',
                'description' => 'Get one script',
                'strict' => true,
                'parameters' => [
                    ['name' => 'script_id', 'type' => 'integer', 'required' => true, 'description' => 'Script id'],
                ],
            ],
            [
                'name' => 'script_create',
                'description' => 'Create a script record. path is the stored file path.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Script name'],
                    ['name' => 'path', 'type' => 'string', 'required' => true, 'description' => 'File path'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'php, twiml, or other type'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'What it does'],
                ],
            ],
            [
                'name' => 'script_update',
                'description' => 'Update a script',
                'strict' => true,
                'parameters' => [
                    ['name' => 'script_id', 'type' => 'integer', 'required' => true, 'description' => 'Script id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Script name'],
                    ['name' => 'path', 'type' => 'string', 'required' => false, 'description' => 'File path'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'Type'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'What it does'],
                    ['name' => 'is_active', 'type' => 'boolean', 'required' => false, 'description' => 'Active'],
                ],
            ],
            [
                'name' => 'script_execute',
                'description' => 'Mark a script as executed. Only call this when they clearly ask to run it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'script_id', 'type' => 'integer', 'required' => true, 'description' => 'Script id'],
                ],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin();
    }

    private function present(Script $row, bool $detail = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'type' => $row->type,
            'path' => $row->path,
            'is_active' => (bool) $row->is_active,
            'execution_count' => $row->execution_count,
        ];
        if ($detail) {
            $data['description'] = $row->description;
            $data['return_type'] = $row->return_type;
            $data['last_executed_at'] = optional($row->last_executed_at)->toIso8601String();
        }

        return $data;
    }
}
