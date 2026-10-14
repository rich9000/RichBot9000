<?php

namespace App\Services\Executors;

use App\Models\Conversation;
use App\Services\CallRecordPurgeService;
use InvalidArgumentException;

class ConversationListExecutor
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

    public function conversation_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = Conversation::query()->orderByDesc('updated_at');
        $mine = ! array_key_exists('mine', $arguments) || $arguments['mine'];
        if ($mine || ! (method_exists($this->user, 'isAdmin') && $this->user->isAdmin())) {
            $query->where('user_id', $this->user->id);
        }
        if (! empty($arguments['type'])) {
            $query->where('type', $arguments['type']);
        }
        [$limit, $offset] = $this->pageWindow($arguments, 40, 100);
        $total = (clone $query)->toBase()->getCountForPagination();
        $rows = $query->offset($offset)->limit($limit)->get()->map(fn (Conversation $row) => [
            'id' => $row->id,
            'title' => $row->title,
            'type' => $row->type,
            'status' => $row->status,
            'assistant_id' => $row->assistant_id,
            'updated_at' => optional($row->updated_at)->toIso8601String(),
        ]);

        return [
            'success' => true,
            'data' => $rows,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    public function conversation_records_delete($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Only an admin can delete call records.'];
        }
        $dryRun = ! array_key_exists('dry_run', $arguments) || $this->truthy($arguments['dry_run']);
        if (! $dryRun && ! $this->truthy($arguments['confirm'] ?? false)) {
            return ['success' => false, 'error' => 'Pass dry_run true first. Delete only when confirm is true.'];
        }
        try {
            $result = app(CallRecordPurgeService::class)->purge($arguments, $dryRun, $this->user, 'tool');
        } catch (InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        return ['success' => true, 'data' => $result];
    }

    public function call_retention_set($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Only an admin can set call retention.'];
        }
        $days = $arguments['days'] ?? null;
        if ($days === '' || $days === null) {
            $days = null;
        } else {
            $days = (int) $days;
        }
        try {
            $result = app(CallRecordPurgeService::class)->setRetention(
                isset($arguments['assistant_id']) ? (int) $arguments['assistant_id'] : null,
                isset($arguments['path_id']) ? (int) $arguments['path_id'] : null,
                $days
            );
        } catch (InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        return ['success' => true, 'data' => $result];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'conversation_list',
                'description' => 'List recent conversations for this user',
                'strict' => true,
                'parameters' => [
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'chat, cronbot, phone_call, sms'],
                    ['name' => 'mine', 'type' => 'boolean', 'required' => false, 'description' => 'Only this user. Default true.'],
                    ['name' => 'limit', 'type' => 'integer', 'required' => false, 'description' => 'Page size, default 40, max 100'],
                    ['name' => 'offset', 'type' => 'integer', 'required' => false, 'description' => 'Rows to skip'],
                    ['name' => 'page', 'type' => 'integer', 'required' => false, 'description' => '1-based page. Used when offset is omitted'],
                ],
            ],
            [
                'name' => 'conversation_records_delete',
                'description' => 'Admin. Count or delete conversations, transcripts, text logs, caller numbers, and local recording files for one assistant and/or one path, optionally in a date range. Dry-run is the default and deletes nothing. call_start with record_call false still stores the transcript as messages and the dialed number on the conversation. Audio files are stored only when a recording was saved. Refuses the Richbot9000 and Rainbow 785/866 lines.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant whose conversations to count or delete'],
                    ['name' => 'path_id', 'type' => 'integer', 'required' => false, 'description' => 'Conversation path whose conversations to count or delete'],
                    ['name' => 'date_from', 'type' => 'string', 'required' => false, 'description' => 'Include records created on or after this date'],
                    ['name' => 'date_to', 'type' => 'string', 'required' => false, 'description' => 'Include records created on or before this date'],
                    ['name' => 'dry_run', 'type' => 'boolean', 'required' => false, 'description' => 'Count only. Default true.'],
                    ['name' => 'confirm', 'type' => 'boolean', 'required' => false, 'description' => 'Must be true, with dry_run false, to delete'],
                ],
            ],
            [
                'name' => 'call_retention_set',
                'description' => 'Admin. Set how many days to keep call and conversation records for one assistant or one path. Blank days keeps them forever. A daily job deletes older rows. Does not change the Richbot9000 or Rainbow 785/866 lines.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant to set. Omit when setting a path.'],
                    ['name' => 'path_id', 'type' => 'integer', 'required' => false, 'description' => 'Conversation path to set. Omit when setting an assistant.'],
                    ['name' => 'days', 'type' => 'integer', 'required' => false, 'description' => 'Days to keep. Blank keeps records forever.'],
                ],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin();
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function pageWindow(array $arguments, int $default, int $max): array
    {
        $limit = (int) ($arguments['limit'] ?? $arguments['per_page'] ?? $default);
        if ($limit < 1) {
            $limit = $default;
        }
        $limit = min($max, $limit);
        $offset = array_key_exists('offset', $arguments) ? (int) $arguments['offset'] : null;
        if ($offset === null && isset($arguments['page'])) {
            $offset = (max(1, (int) $arguments['page']) - 1) * $limit;
        }
        $offset = max(0, (int) $offset);

        return [$limit, $offset];
    }
}
