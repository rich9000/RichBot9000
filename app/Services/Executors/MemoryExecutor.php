<?php

namespace App\Services\Executors;

use App\Models\Memory;

/**
 * Key/value memory that lasts across conversations.
 * Account memories are shared by every assistant on the account; assistant memories only by that assistant.
 */
class MemoryExecutor
{
    public const MAX_NAME = 191;

    public const MAX_VALUE = 20000;

    public const MAX_PER_PAGE = 50;

    private $user;

    private $assistant;

    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setAssistant($assistant)
    {
        $this->assistant = $assistant;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function memory_save($arguments)
    {
        if ($error = $this->needsUser()) {
            return $error;
        }
        $name = $this->cleanName($arguments['name'] ?? '');
        $value = (string) ($arguments['value'] ?? '');
        if ($name === '') {
            return ['success' => false, 'error' => 'name is required, for example "customer.ethan.phone".'];
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            return ['success' => false, 'error' => 'name is longer than '.self::MAX_NAME.' characters.'];
        }
        if ($value === '') {
            return ['success' => false, 'error' => 'value is required. To forget something, use memory_delete.'];
        }
        if (mb_strlen($value) > self::MAX_VALUE) {
            return ['success' => false, 'error' => 'value is longer than '.self::MAX_VALUE.' characters.'];
        }
        $scope = $this->scopeId($arguments['scope'] ?? 'account');
        if ($scope === null) {
            return ['success' => false, 'error' => 'scope "assistant" needs an assistant. Use scope "account".'];
        }

        $memory = Memory::query()->firstOrNew([
            'user_id' => $this->user->id,
            'assistant_id' => $scope,
            'name' => $name,
        ]);
        $created = ! $memory->exists;
        $memory->value = $value;
        $memory->saved_by_assistant_id = $this->assistant?->id;
        $memory->conversation_id = $this->conversation?->id;
        $memory->save();

        return [
            'success' => true,
            'message' => ($created ? 'Saved' : 'Updated').' '.$name.'.',
            'data' => $this->present($memory, true),
        ];
    }

    public function memory_get($arguments)
    {
        if ($error = $this->needsUser()) {
            return $error;
        }
        $name = $this->cleanName($arguments['name'] ?? '');
        if ($name === '') {
            return ['success' => false, 'error' => 'name is required.'];
        }
        $query = Memory::query()->visibleTo($this->user->id, $this->assistant?->id)->where('name', $name);
        if (! empty($arguments['scope'])) {
            $scope = $this->scopeId($arguments['scope']);
            $query->where('assistant_id', $scope ?? -1);
        }
        // This assistant's own memory wins over the account one with the same name.
        $memory = $query->orderByDesc('assistant_id')->first();
        if (! $memory) {
            return ['success' => false, 'error' => 'Nothing saved as '.$name.'. Try memory_search with a wildcard.'];
        }

        return ['success' => true, 'data' => $this->present($memory, true)];
    }

    public function memory_list($arguments)
    {
        if ($error = $this->needsUser()) {
            return $error;
        }
        $query = $this->scoped(Memory::query()->visibleTo($this->user->id, $this->assistant?->id), $arguments);

        return $this->page($query->orderByDesc('updated_at')->orderByDesc('id'), $arguments);
    }

    public function memory_search($arguments)
    {
        if ($error = $this->needsUser()) {
            return $error;
        }
        $raw = trim((string) ($arguments['query'] ?? ''));
        if ($raw === '') {
            return ['success' => false, 'error' => 'query is required. Use * as a wildcard, for example "customer.*.phone".'];
        }
        $in = strtolower((string) ($arguments['in'] ?? 'both'));
        if (! in_array($in, ['name', 'value', 'both'], true)) {
            return ['success' => false, 'error' => 'in must be name, value, or both.'];
        }
        $query = $this->scoped(Memory::query()->visibleTo($this->user->id, $this->assistant?->id), $arguments)
            ->matching($raw, $in);

        return $this->page($query->orderByDesc('updated_at')->orderByDesc('id'), $arguments);
    }

    public function memory_delete($arguments)
    {
        if ($error = $this->needsUser()) {
            return $error;
        }
        $name = $this->cleanName($arguments['name'] ?? '');
        $scope = $this->scopeId($arguments['scope'] ?? 'account');
        if ($name === '' || $scope === null) {
            return ['success' => false, 'error' => 'name and a valid scope are required.'];
        }
        $deleted = Memory::query()->where('user_id', $this->user->id)->where('assistant_id', $scope)->where('name', $name)->delete();

        return $deleted
            ? ['success' => true, 'message' => 'Forgot '.$name.'.']
            : ['success' => false, 'error' => 'Nothing saved as '.$name.' in that scope.'];
    }

    private function needsUser(): ?array
    {
        return $this->user ? null : ['success' => false, 'error' => 'Memory needs a signed-in account.'];
    }

    /**
     * "account" (default) is 0; "assistant" is this assistant's id, or null when there is no assistant.
     */
    private function scopeId($scope): ?int
    {
        $scope = strtolower(trim((string) $scope));
        if ($scope === '' || $scope === 'account') {
            return Memory::ACCOUNT;
        }
        if ($scope === 'assistant') {
            return $this->assistant?->id ? (int) $this->assistant->id : null;
        }

        return null;
    }

    private function scoped($query, array $arguments)
    {
        if (empty($arguments['scope'])) {
            return $query;
        }
        $scope = $this->scopeId($arguments['scope']);

        return $query->where('assistant_id', $scope ?? -1);
    }

    private function page($query, array $arguments): array
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($arguments['per_page'] ?? 20)));
        $page = max(1, (int) ($arguments['page'] ?? 1));
        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get();

        return [
            'success' => true,
            'data' => [
                'items' => $rows->map(fn (Memory $m) => $this->present($m, false))->values()->all(),
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $page * $perPage < $total,
            ],
        ];
    }

    private function cleanName($name): string
    {
        return trim(preg_replace('/\s+/', ' ', (string) $name));
    }

    private function present(Memory $memory, bool $full): array
    {
        $value = (string) $memory->value;

        return [
            'name' => $memory->name,
            'value' => $full || mb_strlen($value) <= 300 ? $value : mb_substr($value, 0, 300).'…',
            'scope' => $memory->label(),
            'updated_at' => $memory->updated_at?->toIso8601String(),
        ];
    }
}
