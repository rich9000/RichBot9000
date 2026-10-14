<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\User;
use App\Services\TokenBudget;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TeleprompterSessionService
{
    public const PROMPT_LIMIT = 800;

    /**
     * @return array{session_id: string, client_secret: string, expires_at: int|null, conversation_id: string}
     */
    public function createForUser(User $user, ?string $prompt = null, ?string $name = null): array
    {
        TokenBudget::assertCanSpend((int) $user->id);
        $session = $this->create($prompt);
        $clipped = $this->clipPrompt($prompt);
        $title = trim((string) $name);
        $conversation = Conversation::create([
            'title' => $title !== '' ? $title : 'Teleprompter',
            'user_id' => $user->id,
            'type' => 'teleprompter',
            'status' => 'active',
            'prompt' => $clipped !== '' ? $clipped : null,
        ]);
        $note = 'Teleprompter listen'.($title !== '' ? ' · '.$title : '');
        $conversation->addMessage('system', $clipped !== '' ? $note."\n\n".$clipped : $note);
        $session['conversation_id'] = $conversation->id;

        return $session;
    }

    /**
     * @return array{session_id: string, client_secret: string, expires_at: int|null}
     */
    public function create(?string $prompt = null): array
    {
        $apiKey = config('services.openai.api_key') ?: env('OPENAI_API_KEY');
        if (! $apiKey) {
            throw new RuntimeException('Speech-to-text is not configured.');
        }

        $prompt = $this->clipPrompt($prompt);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$apiKey,
            'Content-Type' => 'application/json',
        ])->post('https://api.openai.com/v1/realtime/client_secrets', [
            'session' => [
                'type' => 'transcription',
                'audio' => [
                    'input' => [
                        'format' => [
                            'type' => 'audio/pcm',
                            'rate' => 24000,
                        ],
                        'transcription' => [
                            'model' => 'gpt-4o-transcribe',
                            'language' => 'en',
                            'prompt' => $prompt,
                        ],
                        'turn_detection' => [
                            'type' => 'server_vad',
                            'threshold' => 0.5,
                            'prefix_padding_ms' => 300,
                            'silence_duration_ms' => 200,
                        ],
                    ],
                ],
            ],
        ]);

        if (! $response->successful()) {
            $message = $response->json('error.message')
                ?: $response->json('message')
                ?: 'Could not start live transcription.';
            throw new RuntimeException((string) $message);
        }

        $data = $response->json() ?: [];
        $secret = $data['value'] ?? ($data['client_secret']['value'] ?? null);
        $sessionId = $data['session']['id'] ?? ($data['id'] ?? null);
        if (! $secret || ! $sessionId) {
            throw new RuntimeException('Could not start live transcription.');
        }

        return [
            'session_id' => (string) $sessionId,
            'client_secret' => (string) $secret,
            'expires_at' => isset($data['expires_at'])
                ? (int) $data['expires_at']
                : (isset($data['client_secret']['expires_at']) ? (int) $data['client_secret']['expires_at'] : null),
        ];
    }

    public function appendHeard(Conversation $conversation, string $text): void
    {
        $this->assertTeleprompter($conversation);
        $line = trim($text);
        if ($line === '') {
            return;
        }
        $conversation->addMessage('user', $line);
    }

    public function stop(Conversation $conversation, ?int $audioMs = null, ?array $usage = null): void
    {
        $this->assertTeleprompter($conversation);
        if ($conversation->status !== 'completed') {
            $conversation->status = 'completed';
            $conversation->save();
        }
        UsageContext::using((int) $conversation->user_id, $conversation->id, function () use ($audioMs, $usage) {
            if ($usage) {
                UsageRecorder::recordRealtime($usage, 'gpt-4o-transcribe', 'TeleprompterSessionService::stop');
            }
            UsageRecorder::recordTranscription(
                'gpt-4o-transcribe',
                $audioMs,
                'TeleprompterSessionService::stop',
                $usage ?: []
            );
        });
    }

    public function clipPrompt(?string $prompt): string
    {
        $text = trim((string) $prompt);
        if ($text === '') {
            return '';
        }
        if (mb_strlen($text) > self::PROMPT_LIMIT) {
            return trim(mb_substr($text, 0, self::PROMPT_LIMIT));
        }

        return $text;
    }

    private function assertTeleprompter(Conversation $conversation): void
    {
        if (($conversation->type ?? '') !== 'teleprompter') {
            throw new RuntimeException('That conversation is not a teleprompter session.');
        }
    }
}
