<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class Queue extends Model
{
    public const TYPE_EMAIL = 'richbot9000_email';

    public const TYPE_WEBHOOK = 'webhook';

    public const CALLBACK_REQUEST = 'request';

    public const CALLBACK_QUEUE = 'queue';

    public const CALLBACK_REQUEST_OR_QUEUE = 'request_or_queue';

    public const CALLBACK_SOURCES = [
        self::CALLBACK_REQUEST,
        self::CALLBACK_QUEUE,
        self::CALLBACK_REQUEST_OR_QUEUE,
    ];

    protected $fillable = [
        'user_id',
        'name',
        'type',
        'email',
        'password',
        'webhook_token',
        'callback_source',
        'callback_url',
        'callback_token',
        'steps',
        'playbook_id',
        'playbook_assistant_id',
        'is_active',
        'last_run_at',
        'last_error',
    ];

    protected $hidden = [
        'password',
        'webhook_token',
        'callback_token',
    ];

    protected $appends = [
        'password_set',
        'type_label',
        'normalized_steps',
        'webhook_url',
        'source_label',
        'callback_token_set',
        'callback_source_label',
    ];

    protected $casts = [
        'steps' => 'array',
        'is_active' => 'boolean',
        'last_run_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function playbook(): BelongsTo
    {
        return $this->belongsTo(AiPlaybook::class, 'playbook_id');
    }

    public function playbookAssistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class, 'playbook_assistant_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(QueueItem::class)->orderByDesc('id');
    }

    public function getPasswordSetAttribute(): bool
    {
        return filled($this->attributes['password'] ?? null);
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            self::TYPE_EMAIL => 'Richbot9000 Email',
            self::TYPE_WEBHOOK => 'Webhook',
            default => (string) $this->type,
        };
    }

    public function isEmail(): bool
    {
        return $this->type === self::TYPE_EMAIL;
    }

    public function isWebhook(): bool
    {
        return $this->type === self::TYPE_WEBHOOK;
    }

    public static function newWebhookToken(): string
    {
        return Str::random(48);
    }

    public function callbackSource(): string
    {
        $source = (string) ($this->callback_source ?? self::CALLBACK_REQUEST);

        return in_array($source, self::CALLBACK_SOURCES, true) ? $source : self::CALLBACK_REQUEST;
    }

    public function getCallbackSourceLabelAttribute(): string
    {
        return match ($this->callbackSource()) {
            self::CALLBACK_QUEUE => 'This queue',
            self::CALLBACK_REQUEST_OR_QUEUE => 'Request, else this queue',
            default => 'Each request',
        };
    }

    public function getCallbackTokenSetAttribute(): bool
    {
        return filled($this->attributes['callback_token'] ?? null);
    }

    public function getWebhookUrlAttribute(): ?string
    {
        $token = (string) ($this->attributes['webhook_token'] ?? '');
        if ($token === '' || ! $this->isWebhook()) {
            return null;
        }

        return url('/api/queues/hooks/'.$token);
    }

    public function getSourceLabelAttribute(): string
    {
        if ($this->isWebhook()) {
            return 'Webhook';
        }

        return (string) ($this->email ?? '');
    }

    public function decryptedPassword(): string
    {
        $raw = (string) ($this->attributes['password'] ?? '');
        if ($raw === '') {
            return '';
        }
        try {
            return Crypt::decryptString($raw);
        } catch (\Throwable $e) {
            return $raw;
        }
    }

    public function setPasswordAttribute(?string $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $this->attributes['password'] = Crypt::encryptString($value);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function normalizedSteps(): array
    {
        $steps = is_array($this->steps) ? $this->steps : [];
        $out = [];
        foreach (array_values($steps) as $index => $step) {
            if (! is_array($step)) {
                continue;
            }
            $handler = ($step['handler'] ?? 'assistant') === 'conversation_path'
                ? 'conversation_path'
                : 'assistant';
            $out[] = [
                'handler' => $handler,
                'assistant_id' => $handler === 'assistant' ? (int) ($step['assistant_id'] ?? 0) : null,
                'conversation_path_id' => $handler === 'conversation_path' ? (int) ($step['conversation_path_id'] ?? 0) : null,
                'prompt' => (string) ($step['prompt'] ?? ''),
                'build_context' => array_key_exists('build_context', $step)
                    ? (bool) $step['build_context']
                    : true,
                'index' => $index,
            ];
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getNormalizedStepsAttribute(): array
    {
        $steps = $this->normalizedSteps();
        $assistantIds = array_values(array_filter(array_column($steps, 'assistant_id')));
        $pathIds = array_values(array_filter(array_column($steps, 'conversation_path_id')));
        $assistants = $assistantIds
            ? Assistant::query()->whereIn('id', $assistantIds)->pluck('name', 'id')
            : collect();
        $paths = $pathIds
            ? ConversationPath::query()->whereIn('id', $pathIds)->pluck('name', 'id')
            : collect();
        foreach ($steps as &$step) {
            $step['assistant_name'] = $step['assistant_id'] ? ($assistants[$step['assistant_id']] ?? null) : null;
            $step['conversation_path_name'] = $step['conversation_path_id']
                ? ($paths[$step['conversation_path_id']] ?? null)
                : null;
        }

        return $steps;
    }
}
