<?php

namespace App\Services\Executors;

use App\Models\Orchestrator;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class OrchestratorBuilderExecutor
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

    public function orchestrator_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->query()->orderBy('name')->get()->map(fn (Orchestrator $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function orchestrator_get($arguments)
    {
        $row = $this->find($arguments['orchestrator_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Orchestrator not found'];
        }
        $row->load('assistants:id,name');

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function orchestrator_create($arguments)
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
            $row = Orchestrator::create([
                'user_id' => $this->user->id,
                'name' => $arguments['name'],
                'slug' => Str::slug($arguments['name']).'-'.$this->user->id.'-'.substr(uniqid(), -4),
                'description' => $arguments['description'] ?? null,
                'is_active' => true,
                'is_default' => false,
            ]);

            return ['success' => true, 'data' => $this->present($row)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'orchestrator_list',
                'description' => 'List orchestrators this account owns',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'orchestrator_get',
                'description' => 'Get one orchestrator and its department assistants',
                'strict' => true,
                'parameters' => [
                    ['name' => 'orchestrator_id', 'type' => 'integer', 'required' => true, 'description' => 'Orchestrator id'],
                ],
            ],
            [
                'name' => 'orchestrator_create',
                'description' => 'Create an orchestrator owned by this account. Attach a primary assistant in the app after it exists.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'What this desk does'],
                ],
            ],
        ];
    }

    private function query()
    {
        $query = Orchestrator::query()->where('is_active', true);
        if (! ($this->user && CatalogAccess::isCatalogAdmin($this->user))) {
            $query->where('user_id', $this->user->id);
        }

        return $query;
    }

    private function find($id): ?Orchestrator
    {
        if (! $id || ! $this->user) {
            return null;
        }

        return $this->query()->find($id);
    }

    private function present(Orchestrator $row, bool $full = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'description' => $row->description,
            'primary_assistant_id' => $row->primary_assistant_id,
        ];
        if ($full) {
            $data['assistants'] = $row->assistants->map(fn ($assistant) => [
                'id' => $assistant->id,
                'name' => $assistant->name,
            ])->values();
        }

        return $data;
    }
}
