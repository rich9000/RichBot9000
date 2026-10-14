<?php

namespace App\Services;

use App\Models\AiJob;
use App\Models\Conversation;
use Illuminate\Support\Facades\Auth;

class UsageContext
{
    private static ?int $userId = null;

    private static ?string $conversationId = null;

    private static ?int $assistantId = null;

    private static ?string $subjectType = null;

    private static ?string $subjectId = null;

    private static int $depth = 0;

    public static function set(?int $userId, ?string $conversationId): void
    {
        self::$userId = $userId;
        self::$conversationId = $conversationId;
    }

    public static function setAssistant(?int $assistantId): void
    {
        self::$assistantId = $assistantId && $assistantId > 0 ? $assistantId : null;
    }

    public static function clear(): void
    {
        self::$userId = null;
        self::$conversationId = null;
        self::$assistantId = null;
        self::$subjectType = null;
        self::$subjectId = null;
        self::$depth = 0;
    }

    public static function using(?int $userId, ?string $conversationId, callable $callback): mixed
    {
        $prevUser = self::$userId;
        $prevConversation = self::$conversationId;
        $prevAssistant = self::$assistantId;
        $prevSubjectType = self::$subjectType;
        $prevSubjectId = self::$subjectId;
        self::$userId = $userId ?? $prevUser;
        self::$conversationId = $conversationId ?? $prevConversation;
        self::$depth++;
        try {
            return $callback();
        } finally {
            self::$depth--;
            if (self::$depth <= 0) {
                self::clear();
            } else {
                self::$userId = $prevUser;
                self::$conversationId = $prevConversation;
                self::$assistantId = $prevAssistant;
                self::$subjectType = $prevSubjectType;
                self::$subjectId = $prevSubjectId;
            }
        }
    }

    public static function userId(): ?int
    {
        if (self::$userId) {
            return self::$userId;
        }
        $id = Auth::id();

        return $id ? (int) $id : null;
    }

    public static function conversationId(): ?string
    {
        return self::$conversationId;
    }

    public static function assistantId(): ?int
    {
        return self::$assistantId;
    }

    public static function subjectType(): ?string
    {
        return self::$subjectType;
    }

    public static function subjectId(): ?string
    {
        return self::$subjectId;
    }

    /**
     * Assistant and subject already stored on the conversation or its latest job.
     * CronBot and queue win over the playbook they started.
     *
     * @return array{0: ?int, 1: ?string, 2: ?string}
     */
    public static function infer(string $conversationId): array
    {
        $assistantId = null;
        $type = null;
        $subjectId = null;
        $conversation = Conversation::query()->find($conversationId);
        if ($conversation) {
            if ($conversation->assistant_id) {
                $assistantId = (int) $conversation->assistant_id;
            }
            $state = is_array($conversation->path_state) ? $conversation->path_state : [];
            if (! empty($state['cronbot_id'])) {
                $type = 'cronbot';
                $subjectId = (string) $state['cronbot_id'];
            } elseif (! empty($state['queue_id'])) {
                $type = 'queue';
                $subjectId = (string) $state['queue_id'];
            }
        }

        if ($type === null) {
            $job = AiJob::query()
                ->where('conversation_id', $conversationId)
                ->orderByDesc('id')
                ->first(['ai_playbook_id', 'fired_by']);
            if ($job) {
                $fired = is_array($job->fired_by) ? $job->fired_by : [];
                $kind = (string) ($fired['kind'] ?? '');
                if ($kind === 'cronbot' && ! empty($fired['id'])) {
                    $type = 'cronbot';
                    $subjectId = (string) $fired['id'];
                } elseif ($kind === 'queue' && ! empty($fired['queue_id'])) {
                    $type = 'queue';
                    $subjectId = (string) $fired['queue_id'];
                } elseif ($job->ai_playbook_id) {
                    $type = 'playbook';
                    $subjectId = (string) $job->ai_playbook_id;
                }
            }
        }

        return [$assistantId, self::subjectTypeOrNull($type), $subjectId];
    }

    public static function subjectTypeOrNull(mixed $type): ?string
    {
        $type = strtolower(trim((string) $type));

        return in_array($type, ['cronbot', 'queue', 'playbook'], true) ? $type : null;
    }
}
