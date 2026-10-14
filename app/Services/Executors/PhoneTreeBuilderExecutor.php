<?php

namespace App\Services\Executors;

use App\Models\PhoneTree;
use App\Models\PhoneTreeMenu;
use App\Models\PhoneTreeNumber;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PhoneTreeBuilderExecutor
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

    public function phone_tree_list($arguments)
    {
        if (! $this->allowed()) {
            return ['success' => false, 'error' => 'Phone tree access required'];
        }
        $rows = PhoneTree::query()->with('numbers')->orderByDesc('id')->get()
            ->map(fn (PhoneTree $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function phone_tree_get($arguments)
    {
        if (! $this->allowed()) {
            return ['success' => false, 'error' => 'Phone tree access required'];
        }
        $row = PhoneTree::query()->with(['numbers', 'menus'])->find($arguments['phone_tree_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Phone tree not found'];
        }

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function phone_tree_create($arguments)
    {
        if (! $this->allowed()) {
            return ['success' => false, 'error' => 'Phone tree access required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'welcome_message' => 'nullable|string',
            'phone_number' => 'nullable|string|max:32',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $tree = DB::transaction(function () use ($arguments) {
                $tree = PhoneTree::create([
                    'name' => $arguments['name'],
                    'description' => $arguments['description'] ?? null,
                    'welcome_message' => $arguments['welcome_message'] ?: 'Hello. Please make a selection.',
                    'timeout_message' => 'I did not get that. Please try again.',
                    'invalid_input_message' => 'That is not a valid option.',
                    'max_retries' => 3,
                    'timeout_seconds' => 5,
                    'is_active' => true,
                    'created_by' => $this->user->id,
                    'updated_by' => $this->user->id,
                ]);
                $menu = PhoneTreeMenu::create([
                    'phone_tree_id' => $tree->id,
                    'name' => 'Main menu',
                    'prompt_message' => $tree->welcome_message,
                    'welcome_message' => $tree->welcome_message,
                    'timeout_message' => $tree->timeout_message,
                    'invalid_input_message' => $tree->invalid_input_message,
                    'max_retries' => $tree->max_retries,
                    'timeout_seconds' => $tree->timeout_seconds,
                    'order' => 0,
                    'is_active' => true,
                ]);
                $tree->update(['root_menu_id' => $menu->id]);
                if (! empty($arguments['phone_number'])) {
                    PhoneTreeNumber::create([
                        'phone_tree_id' => $tree->id,
                        'phone_number' => preg_replace('/\D+/', '', $arguments['phone_number']),
                        'is_active' => true,
                    ]);
                }

                return $tree;
            });

            return ['success' => true, 'data' => $this->present($tree->fresh('numbers'))];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function phone_tree_update($arguments)
    {
        if (! $this->allowed()) {
            return ['success' => false, 'error' => 'Phone tree access required'];
        }
        $row = PhoneTree::query()->find($arguments['phone_tree_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Phone tree not found'];
        }
        $payload = [];
        foreach (['name', 'description', 'welcome_message'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (array_key_exists('is_active', $arguments) && $arguments['is_active'] !== '') {
            $payload['is_active'] = (bool) $arguments['is_active'];
        }
        if ($payload) {
            $payload['updated_by'] = $this->user->id;
            $row->update($payload);
        }
        if (! empty($arguments['phone_number'])) {
            PhoneTreeNumber::query()->updateOrCreate(
                [
                    'phone_tree_id' => $row->id,
                    'phone_number' => preg_replace('/\D+/', '', $arguments['phone_number']),
                ],
                ['is_active' => true]
            );
        }

        return ['success' => true, 'data' => $this->present($row->fresh('numbers'), true)];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'phone_tree_list',
                'description' => 'List phone trees and the DIDs mapped to them',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'phone_tree_get',
                'description' => 'Get one phone tree',
                'strict' => true,
                'parameters' => [
                    ['name' => 'phone_tree_id', 'type' => 'integer', 'required' => true, 'description' => 'Phone tree id'],
                ],
            ],
            [
                'name' => 'phone_tree_create',
                'description' => 'Create a phone tree with a main menu. Optional phone_number maps that DID to the tree.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Tree name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Description'],
                    ['name' => 'welcome_message', 'type' => 'string', 'required' => false, 'description' => 'Spoken welcome'],
                    ['name' => 'phone_number', 'type' => 'string', 'required' => false, 'description' => 'DID digits for this tree'],
                ],
            ],
            [
                'name' => 'phone_tree_update',
                'description' => 'Update a phone tree or attach a DID',
                'strict' => true,
                'parameters' => [
                    ['name' => 'phone_tree_id', 'type' => 'integer', 'required' => true, 'description' => 'Phone tree id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Tree name'],
                    ['name' => 'welcome_message', 'type' => 'string', 'required' => false, 'description' => 'Spoken welcome'],
                    ['name' => 'phone_number', 'type' => 'string', 'required' => false, 'description' => 'DID to map to this tree'],
                    ['name' => 'is_active', 'type' => 'boolean', 'required' => false, 'description' => 'Active'],
                ],
            ],
        ];
    }

    private function allowed(): bool
    {
        if (! $this->user) {
            return false;
        }
        if (CatalogAccess::isCatalogAdmin($this->user) || (method_exists($this->user, 'isAdmin') && $this->user->isAdmin())) {
            return true;
        }
        if (method_exists($this->user, 'hasRole')) {
            return $this->user->hasRole(['phone_tree_admin', 'phone_tree_user', 'admin']);
        }

        return false;
    }

    private function present(PhoneTree $row, bool $full = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'description' => $row->description,
            'is_active' => (bool) $row->is_active,
            'is_default' => (bool) $row->is_default,
            'welcome_message' => $row->welcome_message,
            'numbers' => $row->numbers->pluck('phone_number')->filter()->values()->all(),
        ];
        if ($full) {
            $data['menu_count'] = $row->menus->count();
        }

        return $data;
    }
}
