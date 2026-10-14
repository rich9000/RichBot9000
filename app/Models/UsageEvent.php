<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UsageEvent extends Model
{
    protected $fillable = [
        'user_id',
        'conversation_id',
        'assistant_id',
        'subject_type',
        'subject_id',
        'provider',
        'model',
        'kind',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'audio_ms',
        'images',
        'source',
        'data',
    ];

    protected $casts = [
        'data' => 'array',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'total_tokens' => 'integer',
        'audio_ms' => 'integer',
        'images' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    /**
     * @param  iterable<int, string>  $ids
     * @return array<string, array{tokens: int, audio_ms: int, images: int, events: int}>
     */
    public static function statsForConversationIds(iterable $ids): array
    {
        $ids = collect($ids)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return static::query()
            ->selectRaw('conversation_id, COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->whereIn('conversation_id', $ids)
            ->groupBy('conversation_id')
            ->get()
            ->mapWithKeys(function ($row) {
                return [
                    $row->conversation_id => [
                        'tokens' => (int) $row->tokens,
                        'audio_ms' => (int) $row->audio_ms,
                        'images' => (int) $row->images,
                        'events' => (int) $row->event_count,
                    ],
                ];
            })
            ->all();
    }

    /**
     * @return array{events: int, tokens: int, audio_ms: int, images: int, by_kind: array<int, array<string, mixed>>}
     */
    public static function statsForUser(?int $userId): array
    {
        $empty = ['events' => 0, 'tokens' => 0, 'audio_ms' => 0, 'images' => 0, 'by_kind' => []];
        if (! $userId) {
            return $empty;
        }

        $query = static::query()->where('user_id', $userId);
        $totals = (clone $query)
            ->selectRaw('COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->first();
        $byKind = (clone $query)
            ->selectRaw('kind, COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->groupBy('kind')
            ->orderBy('kind')
            ->get()
            ->map(function ($row) {
                return [
                    'kind' => (string) $row->kind,
                    'events' => (int) $row->event_count,
                    'tokens' => (int) $row->tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                ];
            })
            ->all();

        return [
            'events' => (int) ($totals->event_count ?? 0),
            'tokens' => (int) ($totals->tokens ?? 0),
            'audio_ms' => (int) ($totals->audio_ms ?? 0),
            'images' => (int) ($totals->images ?? 0),
            'by_kind' => $byKind,
        ];
    }

    /**
     * @return array<int, array{type: string, conversations: int, tokens: int, audio_ms: int, images: int}>
     */
    public static function statsForUserByConversationType(?int $userId): array
    {
        if (! $userId) {
            return [];
        }

        return static::query()
            ->join('conversations', 'conversations.id', '=', 'usage_events.conversation_id')
            ->where('usage_events.user_id', $userId)
            ->selectRaw("COALESCE(conversations.type, 'chat') as conv_type, COUNT(DISTINCT conversations.id) as conversation_count, COALESCE(SUM(usage_events.total_tokens), 0) as tokens, COALESCE(SUM(usage_events.audio_ms), 0) as audio_ms, COALESCE(SUM(usage_events.images), 0) as images")
            ->groupBy('conv_type')
            ->orderBy('conv_type')
            ->get()
            ->map(function ($row) {
                return [
                    'type' => (string) $row->conv_type,
                    'conversations' => (int) $row->conversation_count,
                    'tokens' => (int) $row->tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                ];
            })
            ->all();
    }

    /**
     * @return array{events: int, tokens: int, audio_ms: int, images: int, by_kind: array<int, array<string, mixed>>}
     */
    public static function siteTotals(): array
    {
        $row = static::query()
            ->selectRaw('COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->first();
        $byKind = static::query()
            ->selectRaw('kind, COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->groupBy('kind')
            ->orderBy('kind')
            ->get()
            ->map(function ($row) {
                return [
                    'kind' => (string) $row->kind,
                    'events' => (int) $row->event_count,
                    'tokens' => (int) $row->tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                ];
            })
            ->all();

        return [
            'events' => (int) ($row->event_count ?? 0),
            'tokens' => (int) ($row->tokens ?? 0),
            'audio_ms' => (int) ($row->audio_ms ?? 0),
            'images' => (int) ($row->images ?? 0),
            'by_kind' => $byKind,
        ];
    }

    /**
     * @return array{events: int, tokens: int, input_tokens: int, output_tokens: int, audio_ms: int, images: int, by_kind: array<int, array<string, mixed>>, by_type: array<int, array<string, mixed>>, by_model: array<int, array<string, mixed>>}
     */
    public static function breakdown(?int $userId = null, ?string $since = null): array
    {
        $query = static::query();
        if ($userId) {
            $query->where('user_id', $userId);
        }
        self::applySince($query, $since);
        $row = (clone $query)
            ->selectRaw('COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->first();

        return [
            'events' => (int) ($row->event_count ?? 0),
            'tokens' => (int) ($row->tokens ?? 0),
            'input_tokens' => (int) ($row->input_tokens ?? 0),
            'output_tokens' => (int) ($row->output_tokens ?? 0),
            'audio_ms' => (int) ($row->audio_ms ?? 0),
            'images' => (int) ($row->images ?? 0),
            'by_kind' => self::groupMeters($query, 'kind', 'kind'),
            'by_type' => self::byConversationType($userId, $since),
            'by_model' => self::groupMeters($query, "COALESCE(model, 'unknown')", 'model'),
        ];
    }

    /**
     * @return array<int, array{user_id: int|null, name: string, email: string|null, events: int, tokens: int, input_tokens: int, output_tokens: int, audio_ms: int, images: int}>
     */
    public static function statsByUser(?string $since = null): array
    {
        $query = static::query()
            ->leftJoin('users', 'users.id', '=', 'usage_events.user_id');
        self::applySince($query, $since);

        return $query
            ->selectRaw('usage_events.user_id, users.name as user_name, users.email as user_email, COUNT(*) as event_count, COALESCE(SUM(usage_events.total_tokens), 0) as tokens, COALESCE(SUM(usage_events.input_tokens), 0) as input_tokens, COALESCE(SUM(usage_events.output_tokens), 0) as output_tokens, COALESCE(SUM(usage_events.audio_ms), 0) as audio_ms, COALESCE(SUM(usage_events.images), 0) as images')
            ->groupBy('usage_events.user_id', 'users.name', 'users.email')
            ->orderByDesc('tokens')
            ->orderByDesc('audio_ms')
            ->get()
            ->map(function ($row) {
                $userId = $row->user_id !== null ? (int) $row->user_id : null;

                return [
                    'user_id' => $userId,
                    'name' => $userId ? (string) ($row->user_name ?: 'User '.$userId) : 'Unattributed',
                    'email' => $row->user_email ? (string) $row->user_email : null,
                    'events' => (int) $row->event_count,
                    'tokens' => (int) $row->tokens,
                    'input_tokens' => (int) $row->input_tokens,
                    'output_tokens' => (int) $row->output_tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array{id: string, title: string|null, type: string, status: string|null, tokens: int, audio_ms: int, images: int, events: int, updated_at: mixed}>
     */
    public static function conversationRows(?int $userId = null, int $limit = 50, ?string $since = null): array
    {
        $query = static::query()
            ->join('conversations', 'conversations.id', '=', 'usage_events.conversation_id');
        if ($userId) {
            $query->where('usage_events.user_id', $userId);
        }
        self::applySince($query, $since);

        return $query
            ->selectRaw("conversations.id, conversations.title, COALESCE(conversations.type, 'chat') as conv_type, conversations.status, conversations.updated_at, COUNT(*) as event_count, COALESCE(SUM(usage_events.total_tokens), 0) as tokens, COALESCE(SUM(usage_events.audio_ms), 0) as audio_ms, COALESCE(SUM(usage_events.images), 0) as images")
            ->groupBy('conversations.id', 'conversations.title', 'conversations.type', 'conversations.status', 'conversations.updated_at')
            ->orderByDesc('tokens')
            ->orderByDesc('audio_ms')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(function ($row) {
                return [
                    'id' => (string) $row->id,
                    'title' => $row->title,
                    'type' => (string) $row->conv_type,
                    'status' => $row->status,
                    'tokens' => (int) $row->tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                    'events' => (int) $row->event_count,
                    'updated_at' => $row->updated_at,
                ];
            })
            ->all();
    }

    /**
     * @return array{events: int, tokens: int, audio_ms: int, images: int}
     */
    public static function unattributedTotals(?string $since = null): array
    {
        $query = static::query()
            ->whereNull('user_id');
        self::applySince($query, $since);
        $row = $query
            ->selectRaw('COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->first();

        return [
            'events' => (int) ($row->event_count ?? 0),
            'tokens' => (int) ($row->tokens ?? 0),
            'audio_ms' => (int) ($row->audio_ms ?? 0),
            'images' => (int) ($row->images ?? 0),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function statsByAssistant(?string $since = null): array
    {
        $query = static::query()
            ->leftJoin('assistants', 'assistants.id', '=', 'usage_events.assistant_id');
        self::applySince($query, $since);

        return $query
            ->selectRaw('usage_events.assistant_id, assistants.name as assistant_name, COUNT(*) as event_count, COALESCE(SUM(usage_events.total_tokens), 0) as tokens, COALESCE(SUM(usage_events.input_tokens), 0) as input_tokens, COALESCE(SUM(usage_events.output_tokens), 0) as output_tokens, COALESCE(SUM(usage_events.audio_ms), 0) as audio_ms, COALESCE(SUM(usage_events.images), 0) as images')
            ->groupBy('usage_events.assistant_id', 'assistants.name')
            ->orderByDesc('tokens')
            ->orderByDesc('audio_ms')
            ->get()
            ->map(function ($row) {
                $id = $row->assistant_id !== null ? (int) $row->assistant_id : null;

                return [
                    'assistant_id' => $id,
                    'name' => $id ? (string) ($row->assistant_name ?: 'Assistant '.$id) : 'No assistant',
                    'events' => (int) $row->event_count,
                    'tokens' => (int) $row->tokens,
                    'input_tokens' => (int) $row->input_tokens,
                    'output_tokens' => (int) $row->output_tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function statsBySubject(?string $since = null): array
    {
        $query = static::query()
            ->whereNotNull('subject_type')
            ->whereNotNull('subject_id');
        self::applySince($query, $since);
        $rows = $query
            ->selectRaw('subject_type, subject_id, COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->groupBy('subject_type', 'subject_id')
            ->orderByDesc('tokens')
            ->orderByDesc('audio_ms')
            ->get();

        $idsFor = function (string $type) use ($rows) {
            return $rows->where('subject_type', $type)
                ->pluck('subject_id')
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();
        };
        $cronbots = $idsFor('cronbot')
            ? ScheduledCronbot::query()->whereIn('id', $idsFor('cronbot'))->pluck('name', 'id')
            : collect();
        $queues = $idsFor('queue')
            ? Queue::query()->whereIn('id', $idsFor('queue'))->pluck('name', 'id')
            : collect();
        $playbooks = $idsFor('playbook')
            ? AiPlaybook::query()->whereIn('id', $idsFor('playbook'))->pluck('name', 'id')
            : collect();

        return $rows->map(function ($row) use ($cronbots, $queues, $playbooks) {
            $type = (string) $row->subject_type;
            $id = (string) $row->subject_id;
            $lookup = match ($type) {
                'cronbot' => $cronbots,
                'queue' => $queues,
                'playbook' => $playbooks,
                default => collect(),
            };
            $name = (string) ($lookup[$id] ?? $lookup[(int) $id] ?? '');
            if ($name === '') {
                $name = ucfirst($type).' '.$id;
            }

            return [
                'subject_type' => $type,
                'subject_id' => $id,
                'name' => $name,
                'events' => (int) $row->event_count,
                'tokens' => (int) $row->tokens,
                'input_tokens' => (int) $row->input_tokens,
                'output_tokens' => (int) $row->output_tokens,
                'audio_ms' => (int) $row->audio_ms,
                'images' => (int) $row->images,
            ];
        })->all();
    }

    private static function applySince($query, ?string $since): void
    {
        if ($since) {
            $query->where('usage_events.created_at', '>=', $since.' 00:00:00');
        }
    }

    private static function byConversationType(?int $userId, ?string $since = null): array
    {
        $query = static::query()
            ->leftJoin('conversations', 'conversations.id', '=', 'usage_events.conversation_id');
        if ($userId) {
            $query->where('usage_events.user_id', $userId);
        }
        self::applySince($query, $since);

        return $query
            ->selectRaw("COALESCE(conversations.type, 'unassigned') as conv_type, COUNT(DISTINCT conversations.id) as conversation_count, COALESCE(SUM(usage_events.total_tokens), 0) as tokens, COALESCE(SUM(usage_events.audio_ms), 0) as audio_ms, COALESCE(SUM(usage_events.images), 0) as images")
            ->groupBy('conv_type')
            ->orderBy('conv_type')
            ->get()
            ->map(function ($row) {
                return [
                    'type' => (string) $row->conv_type,
                    'conversations' => (int) $row->conversation_count,
                    'tokens' => (int) $row->tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                ];
            })
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function groupMeters($query, string $expression, string $alias): array
    {
        return (clone $query)
            ->selectRaw($expression.' as '.$alias.', COUNT(*) as event_count, COALESCE(SUM(total_tokens), 0) as tokens, COALESCE(SUM(input_tokens), 0) as input_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens, COALESCE(SUM(audio_ms), 0) as audio_ms, COALESCE(SUM(images), 0) as images')
            ->groupByRaw($expression)
            ->orderBy($alias)
            ->get()
            ->map(function ($row) use ($alias) {
                return [
                    $alias => (string) ($row->{$alias} ?: 'unknown'),
                    'events' => (int) $row->event_count,
                    'tokens' => (int) $row->tokens,
                    'input_tokens' => (int) $row->input_tokens,
                    'output_tokens' => (int) $row->output_tokens,
                    'audio_ms' => (int) $row->audio_ms,
                    'images' => (int) $row->images,
                ];
            })
            ->all();
    }
}
