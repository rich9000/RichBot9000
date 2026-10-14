<?php

namespace App\Services\Executors;

use App\Models\Role;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class UserBuilderExecutor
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

    public function user_list($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $rows = User::query()->with('roles')->orderBy('name')->limit(200)->get()
            ->map(fn (User $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function user_get($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $row = User::query()->with('roles')->find($arguments['user_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'User not found'];
        }

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function user_create($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'nullable|string|min:8',
            'phone_number' => 'nullable|string|max:32',
            'roles' => 'nullable',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $row = User::create([
                'name' => $arguments['name'],
                'email' => $arguments['email'],
                'password' => $arguments['password'] ?: Str::random(16),
                'phone_number' => $arguments['phone_number'] ?? null,
                'email_verification_token' => Str::random(10),
            ]);
            $roleIds = $this->roleIds($arguments['roles'] ?? $arguments['role_names'] ?? 'user');
            if ($roleIds) {
                $row->roles()->sync($roleIds);
            }

            return ['success' => true, 'data' => $this->present($row->fresh('roles'), true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function user_update($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $row = User::query()->find($arguments['user_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'User not found'];
        }
        $payload = [];
        foreach (['name', 'phone_number'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if ($payload) {
            $row->update($payload);
        }
        if (array_key_exists('roles', $arguments) || array_key_exists('role_names', $arguments)) {
            $ids = $this->roleIds($arguments['roles'] ?? $arguments['role_names'] ?? []);
            if ($ids) {
                $row->roles()->sync($ids);
            }
        }

        return ['success' => true, 'data' => $this->present($row->fresh('roles'), true)];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'user_list',
                'description' => 'List users with roles',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'user_get',
                'description' => 'Get one user',
                'strict' => true,
                'parameters' => [
                    ['name' => 'user_id', 'type' => 'integer', 'required' => true, 'description' => 'User id'],
                ],
            ],
            [
                'name' => 'user_create',
                'description' => 'Create a user. roles is a comma-separated list of role names such as user, admin.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Display name'],
                    ['name' => 'email', 'type' => 'string', 'required' => true, 'description' => 'Email'],
                    ['name' => 'password', 'type' => 'string', 'required' => false, 'description' => 'Password, min 8 characters. Random if omitted.'],
                    ['name' => 'phone_number', 'type' => 'string', 'required' => false, 'description' => 'Phone number'],
                    ['name' => 'roles', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated role names'],
                ],
            ],
            [
                'name' => 'user_update',
                'description' => 'Update a user name, phone, or roles',
                'strict' => true,
                'parameters' => [
                    ['name' => 'user_id', 'type' => 'integer', 'required' => true, 'description' => 'User id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Display name'],
                    ['name' => 'phone_number', 'type' => 'string', 'required' => false, 'description' => 'Phone number'],
                    ['name' => 'roles', 'type' => 'string', 'required' => false, 'description' => 'Comma-separated role names'],
                ],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin();
    }

    private function roleIds($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/\s*,\s*/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }
        if (! is_array($value) || ! $value) {
            return [];
        }
        $ids = [];
        $names = [];
        foreach ($value as $item) {
            if (is_numeric($item)) {
                $ids[] = (int) $item;
            } else {
                $names[] = strtolower(trim((string) $item));
            }
        }
        if ($names) {
            $matched = Role::query()->get()->filter(function (Role $role) use ($names) {
                return in_array(strtolower((string) $role->name), $names, true);
            })->pluck('id')->all();
            $ids = array_merge($ids, $matched);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function present(User $row, bool $detail = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'email' => $row->email,
            'phone_number' => $row->phone_number,
            'roles' => $row->roles->pluck('name')->values()->all(),
            'email_verified' => (bool) $row->email_verified_at,
            'phone_verified' => (bool) $row->phone_verified_at,
        ];
        if ($detail) {
            $data['created_at'] = optional($row->created_at)->toIso8601String();
        }

        return $data;
    }
}
