<?php

namespace App\Services;

use App\Models\UsageEvent;
use Illuminate\Support\Facades\Log;
use Throwable;
use App\Services\TokenBudget;

class UsageRecorder
{
    /**
     * @param  array<string, mixed>  $fields
     */
    public static function record(array $fields): ?UsageEvent
    {
        $kind = trim((string) ($fields['kind'] ?? ''));
        if ($kind === '') {
            return null;
        }

        $tokens = self::normalizeOpenAiUsage($fields['usage'] ?? $fields['data'] ?? []);
        $input = self::intOrNull($fields['input_tokens'] ?? $tokens['input_tokens']);
        $output = self::intOrNull($fields['output_tokens'] ?? $tokens['output_tokens']);
        $total = self::intOrNull($fields['total_tokens'] ?? $tokens['total_tokens']);
        if ($total === null && ($input !== null || $output !== null)) {
            $total = (int) $input + (int) $output;
        }

        $conversationId = self::stringOrNull($fields['conversation_id'] ?? UsageContext::conversationId());
        $assistantId = array_key_exists('assistant_id', $fields)
            ? self::intOrNull($fields['assistant_id'])
            : UsageContext::assistantId();
        $subjectType = array_key_exists('subject_type', $fields)
            ? UsageContext::subjectTypeOrNull($fields['subject_type'])
            : UsageContext::subjectType();
        $subjectId = array_key_exists('subject_id', $fields)
            ? self::stringOrNull($fields['subject_id'])
            : UsageContext::subjectId();
        if ($conversationId && ($assistantId === null || $subjectType === null)) {
            [$inferredAssistant, $inferredType, $inferredId] = UsageContext::infer($conversationId);
            if ($assistantId === null) {
                $assistantId = $inferredAssistant;
            }
            if ($subjectType === null) {
                $subjectType = $inferredType;
                $subjectId = $inferredId;
            }
        }

        $payload = [
            'user_id' => self::intOrNull($fields['user_id'] ?? UsageContext::userId()),
            'conversation_id' => $conversationId,
            'assistant_id' => $assistantId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'provider' => (string) ($fields['provider'] ?? 'openai'),
            'model' => self::stringOrNull($fields['model'] ?? null),
            'kind' => $kind,
            'input_tokens' => $input,
            'output_tokens' => $output,
            'total_tokens' => $total,
            'audio_ms' => self::intOrNull($fields['audio_ms'] ?? null),
            'images' => self::intOrNull($fields['images'] ?? null),
            'source' => self::stringOrNull($fields['source'] ?? null),
            'data' => $fields['data'] ?? ($fields['usage'] ?? null),
        ];

        $hasMeter = $payload['total_tokens'] || $payload['audio_ms'] || $payload['images'];
        if (! $hasMeter && empty($payload['data'])) {
            return null;
        }

        try {
            $event = UsageEvent::create($payload);
            TokenBudget::settle($event);

            return $event;
        } catch (Throwable $e) {
            Log::warning('usage_events insert failed', [
                'error' => $e->getMessage(),
                'kind' => $kind,
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>|null  $usage
     */
    public static function recordChat(?array $usage, ?string $model, string $source = 'OpenAIAssistant::chatCompletions'): ?UsageEvent
    {
        if (! $usage) {
            return null;
        }

        return self::record([
            'kind' => 'chat',
            'model' => $model,
            'usage' => $usage,
            'source' => $source,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $usage
     */
    public static function recordRealtime(?array $usage, ?string $model, string $source = 'realtime'): ?UsageEvent
    {
        if (! $usage) {
            return null;
        }

        $normalized = self::normalizeOpenAiUsage($usage);

        return self::record([
            'kind' => 'realtime',
            'model' => $model,
            'usage' => $usage,
            'input_tokens' => $normalized['input_tokens'],
            'output_tokens' => $normalized['output_tokens'],
            'total_tokens' => $normalized['total_tokens'],
            'source' => $source,
            'data' => $usage,
        ]);
    }

    public static function recordTranscription(?string $model, ?int $audioMs, string $source, array $data = []): ?UsageEvent
    {
        if (! $audioMs && ! $data) {
            return null;
        }

        return self::record([
            'kind' => 'transcription',
            'model' => $model ?: 'whisper-1',
            'audio_ms' => $audioMs,
            'source' => $source,
            'data' => $data ?: null,
        ]);
    }

    public static function recordImages(?string $model, int $count, string $source, array $data = []): ?UsageEvent
    {
        if ($count < 1) {
            return null;
        }

        return self::record([
            'kind' => 'image',
            'model' => $model,
            'images' => $count,
            'source' => $source,
            'data' => $data ?: null,
        ]);
    }

    public static function audioMsFromFile(?string $path): ?int
    {
        if (! $path || ! is_file($path)) {
            return null;
        }
        $bin = trim((string) shell_exec('command -v ffprobe'));
        if ($bin === '') {
            return null;
        }
        $cmd = $bin.' -v error -show_entries format=duration -of csv=p=0 '.escapeshellarg($path).' 2>/dev/null';
        $out = trim((string) shell_exec($cmd));
        if ($out === '' || ! is_numeric($out)) {
            return null;
        }
        $ms = (int) round(((float) $out) * 1000);

        return $ms > 0 ? $ms : null;
    }

    /**
     * @param  mixed  $usage
     * @return array{input_tokens: int|null, output_tokens: int|null, total_tokens: int|null}
     */
    public static function normalizeOpenAiUsage($usage): array
    {
        if (! is_array($usage)) {
            return ['input_tokens' => null, 'output_tokens' => null, 'total_tokens' => null];
        }

        $input = self::intOrNull($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null);
        $output = self::intOrNull($usage['output_tokens'] ?? $usage['completion_tokens'] ?? null);
        $total = self::intOrNull($usage['total_tokens'] ?? null);
        if ($input === null) {
            $details = $usage['input_token_details'] ?? [];
            if (is_array($details)) {
                $input = self::sumInts($details);
            }
        }
        if ($output === null) {
            $details = $usage['output_token_details'] ?? [];
            if (is_array($details)) {
                $output = self::sumInts($details);
            }
        }
        if ($total === null && ($input !== null || $output !== null)) {
            $total = (int) $input + (int) $output;
        }

        return [
            'input_tokens' => $input,
            'output_tokens' => $output,
            'total_tokens' => $total,
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function sumInts(array $details): ?int
    {
        $sum = 0;
        $found = false;
        foreach ($details as $value) {
            if (is_numeric($value)) {
                $sum += (int) $value;
                $found = true;
            }
        }

        return $found ? $sum : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }

        return max(0, (int) $value);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
