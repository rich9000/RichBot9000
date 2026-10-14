<?php

namespace App\Services;

use App\Models\Event;
use App\Models\RemoteRichbot;
use App\Models\User;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RemoteRichbotKeywordService
{
    public function handleTranscript(string $deviceKey, string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $device = RemoteRichbot::where('remote_richbot_id', $deviceKey)->first();
        if (! $device) {
            return [];
        }

        $settings = is_array($device->settings) ? $device->settings : [];
        if (empty($settings['keyword_listen'])) {
            return [];
        }

        $triggers = $device->mediaTriggers()->where('type', 'audio_keyword')->orderBy('id')->get();
        if ($triggers->isEmpty()) {
            return [];
        }

        $user = $device->user_id ? User::find($device->user_id) : null;
        $assistant = $device->assistant_id ? $device->assistant : null;
        $dispatcher = app(ToolDispatcher::class);
        $assistantHits = [];

        foreach ($triggers as $trigger) {
            $word = trim((string) $trigger->prompt);
            if ($word === '') {
                continue;
            }
            $remainder = $this->matchRemainder($text, $word, $trigger->match_mode ?: 'contains_word');
            if ($remainder === null) {
                continue;
            }

            $cooldownKey = 'rr_kw:'.$device->id.':'.$trigger->id;
            if (! Cache::add($cooldownKey, 1, 5)) {
                continue;
            }

            $target = $trigger->target_type ?: 'tool';
            $action = trim((string) $trigger->action);
            $result = null;
            $error = null;

            if ($target === 'assistant') {
                $assistantId = $action !== '' && $action !== 'attached'
                    ? (int) $action
                    : (int) $device->assistant_id;
                $prompt = $remainder !== '' ? $remainder : $text;
                if ($assistantId) {
                    $assistantHits[] = [
                        'assistant_id' => $assistantId,
                        'text' => $prompt,
                        'keyword' => $word,
                    ];
                    $result = ['assistant_id' => $assistantId, 'prompt' => $prompt];
                } else {
                    $error = 'No assistant attached';
                }
            } elseif ($action !== '' && $user) {
                try {
                    $result = $dispatcher->execute($action, $user, [
                        'transcript' => $text,
                        'keyword' => $word,
                        'remainder' => $remainder,
                        'remote_richbot_id' => $device->id,
                    ], $assistant, null, null, false, true);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                    Log::warning('[RemoteRichbot] Keyword tool failed', [
                        'device_id' => $device->id,
                        'keyword' => $word,
                        'tool' => $action,
                        'error' => $error,
                    ]);
                }
            }

            Event::create([
                'remote_richbot_id' => $device->id,
                'event_type' => 'keyword_hit',
                'details' => [
                    'keyword' => $word,
                    'match_mode' => $trigger->match_mode ?: 'contains_word',
                    'target_type' => $target,
                    'tool' => $target === 'tool' ? $action : null,
                    'assistant_id' => $target === 'assistant' ? ($action === 'attached' ? $device->assistant_id : $action) : null,
                    'trigger_id' => $trigger->id,
                    'transcript' => $text,
                    'remainder' => $remainder,
                    'error' => $error,
                    'result' => is_array($result) ? $result : ['output' => $result],
                ],
            ]);

            break;
        }

        return $assistantHits;
    }

    private function matchRemainder(string $transcript, string $phrase, string $mode): ?string
    {
        $haystack = $this->normalize($transcript);
        $needle = $this->normalize($phrase);
        if ($needle === '' || $haystack === '') {
            return null;
        }

        return match ($mode) {
            'exact' => $haystack === $needle ? '' : null,
            'starts_with' => $this->startsWithRemainder($haystack, $needle),
            'contains' => $this->containsRemainder($haystack, $needle, false),
            default => $this->containsRemainder($haystack, $needle, true),
        };
    }

    private function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    private function startsWithRemainder(string $haystack, string $needle): ?string
    {
        if ($haystack === $needle) {
            return '';
        }
        if (str_starts_with($haystack, $needle.' ')) {
            return trim(substr($haystack, strlen($needle)));
        }

        return null;
    }

    private function containsRemainder(string $haystack, string $needle, bool $wholeWord): ?string
    {
        if ($wholeWord) {
            $pattern = '/(?:^|\s)'.preg_quote($needle, '/').'(?:\s|$)/u';
            if (! preg_match($pattern, $haystack, $match, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $end = $match[0][1] + strlen($match[0][0]);

            return trim(substr($haystack, $end));
        }
        $pos = mb_strpos($haystack, $needle);
        if ($pos === false) {
            return null;
        }

        return trim(mb_substr($haystack, $pos + mb_strlen($needle)));
    }
}
