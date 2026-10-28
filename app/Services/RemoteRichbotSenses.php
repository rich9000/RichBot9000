<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Event;
use App\Models\RemoteRichbot;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Look, listen, and speak through a remote RichBot.
 *
 * The bare websocket server saves each device's newest camera still (storeLatestFrame)
 * and pushes queued commands to connected devices every second.
 */
class RemoteRichbotSenses
{
    public const WAIT_SECONDS = 12;

    public static function framePath(string $deviceId): ?string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '', $deviceId);

        return $safe === '' ? null : storage_path('app/remote-richbot/frames/'.$safe.'.jpg');
    }

    /**
     * @return array<string, mixed>
     */
    public function look(RemoteRichbot $device, User $user, string $question, int $waitSeconds = self::WAIT_SECONDS): array
    {
        $question = trim($question) !== '' ? trim($question) : 'Describe what you see.';
        $path = self::framePath((string) $device->remote_richbot_id);
        if (! $path) {
            return ['success' => false, 'error' => 'This device has no id.'];
        }

        clearstatcache(true, $path);
        $before = is_file($path) ? filemtime($path) : 0;
        $fresh = $before && $before >= time() - 2;
        $startedCamera = false;
        if (! $fresh) {
            if (! $this->isOnline($device)) {
                return ['success' => false, 'error' => 'That RichBot is offline. Open its kiosk page and allow the camera.'];
            }
            $this->queue($device, $user, 'start_video');
            $this->queue($device, $user, 'capture_image');
            $startedCamera = true;
            $deadline = microtime(true) + max(1, $waitSeconds);
            do {
                usleep(250000);
                clearstatcache(true, $path);
                $now = is_file($path) ? filemtime($path) : 0;
            } while ($now <= $before && microtime(true) < $deadline);
            if ($now <= $before) {
                $this->queue($device, $user, 'stop_video');

                return ['success' => false, 'error' => 'No picture came back from that RichBot. Check that its kiosk page is open and the camera is allowed.'];
            }
        }

        $jpeg = @file_get_contents($path);
        if ($startedCamera) {
            $this->queue($device, $user, 'stop_video');
        }
        if ($jpeg === false || $jpeg === '') {
            return ['success' => false, 'error' => 'Could not read the picture.'];
        }

        try {
            $answer = $this->askVision($jpeg, $question);
        } catch (\Throwable $e) {
            Log::warning('[RemoteRichbotSenses] Vision failed', ['device' => $device->id, 'error' => $e->getMessage()]);

            return ['success' => false, 'error' => 'The picture was taken but could not be read: '.$e->getMessage()];
        }

        return [
            'success' => true,
            'data' => [
                'remote_richbot_id' => $device->id,
                'name' => $device->name,
                'captured_at' => date(DATE_ATOM, (int) filemtime($path)),
                'question' => $question,
                'answer' => $answer,
            ],
        ];
    }

    /**
     * What the device heard recently: voice transcripts from its room, plus transcript events
     * a device posts itself (for example a Raspberry Pi running Whisper).
     *
     * @return array<string, mixed>
     */
    public function listen(RemoteRichbot $device, int $minutes = 5): array
    {
        $minutes = max(1, min(120, $minutes));
        $since = now()->subMinutes($minutes);
        $heard = [];

        $conversationIds = Conversation::query()
            ->where('room', 'remote-'.$device->remote_richbot_id)
            ->pluck('id');
        if ($conversationIds->isNotEmpty()) {
            $rows = \App\Models\Message::query()
                ->whereIn('conversation_id', $conversationIds)
                ->where('role', 'user')
                ->where('created_at', '>=', $since)
                ->orderBy('created_at')
                ->get(['content', 'created_at']);
            foreach ($rows as $row) {
                $text = is_string($row->content) ? $row->content : json_encode($row->content);
                if (trim((string) $text) !== '') {
                    $heard[] = ['at' => $row->created_at?->toIso8601String(), 'text' => trim($text), 'source' => 'voice'];
                }
            }
        }

        $events = Event::query()
            ->where('remote_richbot_id', $device->id)
            ->whereIn('event_type', ['transcript', 'transcription', 'speech', 'heard', 'whisper'])
            ->where('created_at', '>=', $since)
            ->orderBy('created_at')
            ->get(['details', 'created_at']);
        foreach ($events as $event) {
            $details = is_array($event->details) ? $event->details : (json_decode((string) $event->details, true) ?: []);
            $text = trim((string) ($details['text'] ?? $details['transcript'] ?? ''));
            if ($text !== '') {
                $heard[] = ['at' => $event->created_at?->toIso8601String(), 'text' => $text, 'source' => 'device'];
            }
        }

        $recordings = $device->recordings()
            ->where('started_at', '>=', $since)
            ->orderBy('started_at')
            ->get(['text', 'live_text', 'started_at']);
        foreach ($recordings as $recording) {
            $text = $recording->transcript();
            if ($text !== '') {
                $heard[] = ['at' => $recording->started_at?->toIso8601String(), 'text' => $text, 'source' => 'recording'];
            }
        }

        usort($heard, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return [
            'success' => true,
            'data' => [
                'remote_richbot_id' => $device->id,
                'name' => $device->name,
                'minutes' => $minutes,
                'heard' => $heard,
                'note' => $heard === []
                    ? 'Nothing heard in the last '.$minutes.' minutes. The device needs its microphone on with an assistant attached, or a Pi running Whisper that posts transcript events.'
                    : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function say(RemoteRichbot $device, User $user, string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['success' => false, 'error' => 'text is required'];
        }
        if (! $this->isOnline($device)) {
            return ['success' => false, 'error' => 'That RichBot is offline.'];
        }
        $command = $this->queue($device, $user, 'speak_text', ['text' => mb_substr($text, 0, 1000)]);

        return ['success' => true, 'data' => ['command_id' => $command->id, 'remote_richbot_id' => $device->id]];
    }

    public function isOnline(RemoteRichbot $device): bool
    {
        return $device->last_seen !== null && $device->last_seen->gt(now()->subMinutes(2));
    }

    private function queue(RemoteRichbot $device, User $user, string $command, array $parameters = [])
    {
        return $device->commands()->create([
            'command' => $command,
            'parameters' => $parameters ?: null,
            'status' => 'pending',
            'user_id' => $user->id,
            'richbot_id' => $device->id,
        ]);
    }

    protected function askVision(string $jpeg, string $question): string
    {
        $response = (new OpenAIAssistant())->forProvider('openai')->chatCompletions([
            'model' => config('services.llm.vision_model', 'gpt-4o-mini'),
            'max_tokens' => 500,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'You are looking through a remote RichBot camera. Answer the question briefly. Copy any text, numbers, names, phone numbers, and emails exactly as written. If something is unreadable or not in view, say so instead of guessing.',
                ],
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $question],
                        ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode($jpeg)]],
                    ],
                ],
            ],
        ]);

        $answer = trim((string) ($response['choices'][0]['message']['content'] ?? ''));
        if ($answer === '') {
            throw new \RuntimeException('The vision model returned nothing.');
        }

        return $answer;
    }
}
