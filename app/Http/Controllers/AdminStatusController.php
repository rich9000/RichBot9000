<?php

namespace App\Http\Controllers;

use App\Models\AiModel;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\UsageEvent;
use App\Services\Twilio;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use Illuminate\Http\JsonResponse;
use Twilio\Rest\Client as TwilioClient;

class AdminStatusController extends Controller
{
    public function twilio(): JsonResponse
    {
        $this->ensureAdmin();
        $sid = config('services.twilio.sid') ?: env('TWILIO_SID');
        $token = config('services.twilio.token') ?: env('TWILIO_TOKEN');
        $from = \App\Models\PhoneNumber::twilioCallerId();
        $configured = (bool) ($sid && $token);

        $balance = null;
        $currency = null;
        $numbers = [];
        $error = null;
        if ($configured) {
            try {
                $info = (new Twilio())->getTwilioBalanceInfo();
                $balance = $info['balance'] ?? null;
                $currency = $info['currency'] ?? 'USD';
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
            try {
                $client = new TwilioClient($sid, $token);
                foreach ($client->incomingPhoneNumbers->read([], 40) as $number) {
                    $caps = $number->capabilities;
                    $voice = is_array($caps) ? (bool) ($caps['voice'] ?? false) : (bool) ($caps->voice ?? false);
                    $sms = is_array($caps) ? (bool) ($caps['sms'] ?? false) : (bool) ($caps->sms ?? false);
                    $numbers[] = [
                        'phone_number' => $number->phoneNumber,
                        'friendly_name' => $number->friendlyName,
                        'voice' => $voice,
                        'sms' => $sms,
                        'voice_url' => $number->voiceUrl,
                        'sms_url' => $number->smsUrl,
                    ];
                }
            } catch (\Throwable $e) {
                $error = $error ?: $e->getMessage();
            }
        }

        return response()->json([
            'configured' => $configured,
            'from' => $from,
            'account_sid' => $sid ? ('…'.substr($sid, -4)) : null,
            'balance' => $balance,
            'currency' => $currency,
            'numbers' => $numbers,
            'voice_incoming' => url('/voice/incoming'),
            'conversation_path_call' => url('/api/conversation-path-call/start/{id}'),
            'sms_incoming' => url('/sms/reply'),
            'error' => $error,
        ]);
    }

    public function openai(): JsonResponse
    {
        $this->ensureAdmin();
        $apiKey = config('services.openai.api_key') ?: env('OPENAI_API_KEY');
        $org = config('services.openai.organization') ?: env('OPENAI_ORGANIZATION');
        $configured = (bool) $apiKey;
        $ok = false;
        $error = null;
        $apiModels = [];
        $families = ['chat' => 0, 'realtime' => 0, 'image' => 0, 'audio' => 0, 'embedding' => 0, 'other' => 0];
        $files = [];
        $vectorStores = [];
        $batches = [];
        $fineTunes = [];
        $usageError = null;

        if ($configured) {
            $batch = $this->openaiGetMany([
                'models' => ['path' => '/v1/models'],
                'files' => ['path' => '/v1/files'],
                'vectors' => ['path' => '/v1/vector_stores?limit=50', 'headers' => ['OpenAI-Beta' => 'assistants=v2']],
                'batches' => ['path' => '/v1/batches?limit=50'],
                'tunes' => ['path' => '/v1/fine_tuning/jobs?limit=50'],
                'usage' => ['path' => '/v1/organization/costs?start_time='.(time() - 86400 * 7).'&bucket_width=1d'],
            ]);
            $modelsRes = $batch['models'];
            if ($modelsRes['ok']) {
                $ok = true;
                foreach (($modelsRes['data'] ?? []) as $model) {
                    $id = (string) ($model['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $family = $this->openaiModelFamily($id);
                    $families[$family] = ($families[$family] ?? 0) + 1;
                    $apiModels[] = [
                        'id' => $id,
                        'owned_by' => $model['owned_by'] ?? null,
                        'created' => isset($model['created']) ? (int) $model['created'] : null,
                        'family' => $family,
                    ];
                }
                usort($apiModels, fn ($a, $b) => strcmp($a['id'], $b['id']));
            } else {
                $error = $modelsRes['error'];
            }

            $filesRes = $batch['files'];
            foreach (($filesRes['data'] ?? []) as $file) {
                $files[] = [
                    'id' => $file['id'] ?? null,
                    'filename' => $file['filename'] ?? $file['id'] ?? 'file',
                    'bytes' => $file['bytes'] ?? $file['size'] ?? null,
                    'purpose' => $file['purpose'] ?? null,
                    'status' => $file['status'] ?? null,
                    'created_at' => $file['created_at'] ?? null,
                ];
            }

            $vectorsRes = $batch['vectors'];
            foreach (($vectorsRes['data'] ?? []) as $row) {
                $vectorStores[] = [
                    'id' => $row['id'] ?? null,
                    'name' => $row['name'] ?? null,
                    'status' => $row['status'] ?? null,
                    'file_counts' => $row['file_counts'] ?? null,
                    'created_at' => $row['created_at'] ?? null,
                ];
            }

            $batchRes = $batch['batches'];
            foreach (($batchRes['data'] ?? []) as $row) {
                $batches[] = [
                    'id' => $row['id'] ?? null,
                    'status' => $row['status'] ?? null,
                    'endpoint' => $row['endpoint'] ?? null,
                    'created_at' => $row['created_at'] ?? null,
                ];
            }

            $tuneRes = $batch['tunes'];
            foreach (($tuneRes['data'] ?? []) as $row) {
                $fineTunes[] = [
                    'id' => $row['id'] ?? null,
                    'model' => $row['model'] ?? null,
                    'status' => $row['status'] ?? null,
                    'fine_tuned_model' => $row['fine_tuned_model'] ?? null,
                    'created_at' => $row['created_at'] ?? null,
                ];
            }

            $usageRes = $batch['usage'];
            if (! $usageRes['ok']) {
                $usageError = 'This key cannot read organization usage or billing. An OpenAI admin key is required.';
            }
        }

        $assistantCounts = Assistant::query()
            ->selectRaw('model_id, COUNT(*) as aggregate')
            ->groupBy('model_id')
            ->pluck('aggregate', 'model_id');
        $localModels = AiModel::query()
            ->orderBy('name')
            ->get(['id', 'type', 'name'])
            ->map(function (AiModel $row) use ($assistantCounts) {
                return [
                    'id' => $row->id,
                    'type' => $row->type,
                    'name' => $row->name,
                    'assistants' => (int) ($assistantCounts[$row->id] ?? 0),
                ];
            })
            ->values()
            ->all();

        $conversationRows = Conversation::query()
            ->with(['aiModel:id,name,type', 'assistant:id,name'])
            ->orderByDesc('created_at')
            ->limit(40)
            ->get(['id', 'title', 'type', 'status', 'model', 'model_id', 'assistant_id', 'created_at']);
        $tokenStats = Conversation::tokenStatsForIds($conversationRows->pluck('id'));
        $usageStats = UsageEvent::statsForConversationIds($conversationRows->pluck('id'));
        $tokenTotals = Conversation::tokenTotals();
        $conversations = $conversationRows
            ->map(function ($row) use ($tokenStats, $usageStats) {
                $usage = $tokenStats[$row->id] ?? ['messages' => 0, 'tokens' => 0];
                $billed = $usageStats[$row->id] ?? ['tokens' => 0, 'audio_ms' => 0, 'images' => 0, 'events' => 0];

                return [
                    'id' => $row->id,
                    'title' => $row->title,
                    'type' => $row->type,
                    'status' => $row->status,
                    'model' => $row->model ?: $row->aiModel?->name,
                    'model_type' => $row->aiModel?->type,
                    'assistant' => $row->assistant?->name,
                    'created_at' => optional($row->created_at)?->toIso8601String(),
                    'messages' => $usage['messages'],
                    'tokens' => $usage['tokens'],
                    'billed_tokens' => $billed['tokens'],
                    'audio_ms' => $billed['audio_ms'],
                    'images' => $billed['images'],
                ];
            })
            ->values()
            ->all();

        $highlight = array_values(array_filter(array_column($apiModels, 'id'), function ($id) {
            return str_starts_with($id, 'gpt-') || str_contains($id, 'realtime') || str_contains($id, 'image');
        }));

        return response()->json([
            'configured' => $configured,
            'ok' => $ok,
            'key_suffix' => $apiKey ? ('…'.substr($apiKey, -4)) : null,
            'service_name' => env('OPENAI_API_SERVICE_NAME') ?: null,
            'organization_set' => (bool) $org,
            'models' => array_slice($highlight, 0, 24),
            'api_models' => $apiModels,
            'model_count' => count($apiModels),
            'families' => $families,
            'files' => $files,
            'vector_stores' => $vectorStores,
            'batches' => $batches,
            'fine_tunes' => $fineTunes,
            'usage_error' => $usageError,
            'usage_events' => UsageEvent::siteTotals(),
            'local_models' => $localModels,
            'conversations' => $conversations,
            'conversation_tokens' => $tokenTotals,
            'error' => $error,
        ]);
    }

    public function openaiLogs(): JsonResponse
    {
        $this->ensureAdmin();
        $channel = request()->query('channel', 'incoming');
        $map = [
            'incoming' => storage_path('logs/openai_incoming.log'),
            'outgoing' => storage_path('logs/openai_outgoing.log'),
            'tools' => storage_path('logs/openai_tools.log'),
            'relay' => storage_path('logs/openai.log'),
        ];
        if (! isset($map[$channel])) {
            abort(422, 'Unknown log channel.');
        }

        return response()->json([
            'channel' => $channel,
            'channels' => array_keys($map),
            ...$this->tailLog($map[$channel]),
        ]);
    }

    /**
     * @param  array<string, array{path: string, headers?: array<string, string>}>  $requests
     * @return array<string, array{ok: bool, data: array, error: ?string}>
     */
    private function openaiGetMany(array $requests): array
    {
        $apiKey = config('services.openai.api_key') ?: env('OPENAI_API_KEY');
        $org = config('services.openai.organization') ?: env('OPENAI_ORGANIZATION');
        $missing = ['ok' => false, 'data' => [], 'error' => 'API key is not set.'];
        if (! $apiKey) {
            return array_map(fn () => $missing, $requests);
        }

        $headers = [
            'Authorization' => 'Bearer '.$apiKey,
            'Accept' => 'application/json',
        ];
        if ($org) {
            $headers['OpenAI-Organization'] = $org;
        }

        $client = new Client(['timeout' => 8, 'connect_timeout' => 4, 'http_errors' => false]);
        $promises = [];
        foreach ($requests as $key => $spec) {
            $promises[$key] = $client->getAsync('https://api.openai.com'.$spec['path'], [
                'headers' => array_merge($headers, $spec['headers'] ?? []),
            ]);
        }

        $settled = Utils::settle($promises)->wait();
        $out = [];
        foreach ($requests as $key => $spec) {
            $result = $settled[$key] ?? null;
            if (! is_array($result) || ($result['state'] ?? '') !== 'fulfilled') {
                $reason = is_array($result) ? ($result['reason'] ?? null) : null;
                $out[$key] = [
                    'ok' => false,
                    'data' => [],
                    'error' => $reason instanceof \Throwable ? $reason->getMessage() : 'OpenAI request failed',
                ];
                continue;
            }
            $out[$key] = $this->openaiResult($result['value']);
        }

        return $out;
    }

    private function openaiGet(string $path, array $extraHeaders = []): array
    {
        $apiKey = config('services.openai.api_key') ?: env('OPENAI_API_KEY');
        $org = config('services.openai.organization') ?: env('OPENAI_ORGANIZATION');
        if (! $apiKey) {
            return ['ok' => false, 'data' => [], 'error' => 'API key is not set.'];
        }
        try {
            $headers = array_merge([
                'Authorization' => 'Bearer '.$apiKey,
                'Accept' => 'application/json',
            ], $extraHeaders);
            if ($org) {
                $headers['OpenAI-Organization'] = $org;
            }
            $response = (new Client(['timeout' => 8, 'connect_timeout' => 4, 'http_errors' => false]))
                ->get('https://api.openai.com'.$path, ['headers' => $headers]);

            return $this->openaiResult($response);
        } catch (\Throwable $e) {
            return ['ok' => false, 'data' => [], 'error' => $e->getMessage()];
        }
    }

    private function openaiResult($response): array
    {
        $json = json_decode((string) $response->getBody(), true);
        $ok = $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        $error = is_array($json['error'] ?? null)
            ? (string) ($json['error']['message'] ?? $json['error']['type'] ?? 'OpenAI error')
            : ($ok ? null : 'HTTP '.$response->getStatusCode());

        return [
            'ok' => $ok,
            'data' => is_array($json['data'] ?? null) ? $json['data'] : [],
            'error' => $error,
        ];
    }

    private function openaiModelFamily(string $id): string
    {
        $id = strtolower($id);
        if (str_contains($id, 'realtime')) {
            return 'realtime';
        }
        if (str_contains($id, 'image') || str_starts_with($id, 'dall-e')) {
            return 'image';
        }
        if (str_contains($id, 'whisper') || str_contains($id, 'tts') || str_contains($id, 'audio')) {
            return 'audio';
        }
        if (str_contains($id, 'embed')) {
            return 'embedding';
        }
        if (str_starts_with($id, 'gpt-') || (bool) preg_match('/^o[1-9]/', $id) || str_starts_with($id, 'chatgpt')) {
            return 'chat';
        }

        return 'other';
    }

    /**
     * @return array{exists: bool, bytes: int, truncated: bool, lines: array<int, mixed>}
     */
    private function tailLog(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return ['exists' => false, 'bytes' => 0, 'truncated' => false, 'lines' => []];
        }
        $size = (int) filesize($path);
        $max = 120000;
        $fp = fopen($path, 'r');
        if ($fp === false) {
            return ['exists' => true, 'bytes' => $size, 'truncated' => false, 'lines' => []];
        }
        if ($size > $max) {
            fseek($fp, -$max, SEEK_END);
            fgets($fp);
        }
        $raw = (string) stream_get_contents($fp);
        fclose($fp);
        $raw = preg_replace('/sk-[A-Za-z0-9\-_]{8,}/', 'sk-…', $raw) ?? $raw;
        $rows = [];
        foreach (preg_split("/\n/", $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $json = json_decode($line, true);
            $rows[] = is_array($json) ? $json : ['raw' => $line];
        }

        return [
            'exists' => true,
            'bytes' => $size,
            'truncated' => $size > $max,
            'lines' => array_slice($rows, -200),
        ];
    }

    private function ensureAdmin(): void
    {
        $user = request()->user() ?? auth()->user();
        if (! $user?->isAdmin()) {
            abort(403, 'Admin required.');
        }
    }
}
