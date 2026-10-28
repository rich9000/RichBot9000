<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use App\Models\RemoteRichbot;
use App\Models\RemoteRichbotRecording;
use App\Models\Command;
use App\Models\Media;
use App\Models\Event;
use App\Models\Assistant;
use App\Services\AdminCaller;
use App\Services\RemoteRichbotAccess;
use App\Services\Tools\CatalogAccess;

class RemoteRichbotController extends Controller
{



    public function index(Request $request)
    {
        $user = auth()->user();
        $query = RemoteRichbot::query()->orderByDesc('last_seen');
        if ($request->boolean('mine') || ! app(RemoteRichbotAccess::class)->isDeviceAdmin($user)) {
            $query->where('user_id', $user->id);
        }

        $rows = $query->get();
        foreach ($rows as $row) {
            $row->applyHeartbeat();
        }

        return response()->json($rows);
    }

    public function show($id)
    {
        $richbot = RemoteRichbot::with([
            'media' => function ($query) {
                return $query->orderBy('created_at', 'desc')->limit(10);
            },
            'events' => function ($query) {
                return $query->orderBy('created_at', 'desc')->limit(40);
            },
            'commands' => function ($query) {
                return $query->orderBy('created_at', 'desc')->limit(20);
            },
            'mediaTriggers.events',
            'assistant:id,name',
        ])->findOrFail($id);
        $this->authorizeDevice($richbot);

        $richbot->applyHeartbeat();

        return response()->json($richbot);
    }

    public function sendCommand(Request $request, $id)
    {
        $richbot = $this->authorizeDevice(RemoteRichbot::findOrFail($id));

        $validated = $request->validate([
            'command' => 'required|string',
            'parameters' => 'nullable|array',

        ]);

        $validated['user_id'] = $request->user()->id;
        $validated['richbot_id'] = $richbot->id;


        // Save the command to be processed by the Richbot device
        $richbot->commands()->create($validated);

        return response()->json(['message' => 'Command sent successfully.']);
    }

    public function updateCommand(Request $request, Command $command)
    {
        //$richbot = RemoteRichbot::findOrFail($id);

        $this->authorizeDevice(RemoteRichbot::find($command->remote_richbot_id ?: $command->richbot_id));

        $validated = $request->validate([
            'status' => 'required|string|in:pending,sent,in_progress,completed,failed,cancelled',
        ]);

        $command->update($validated);

        return response()->json(['message' => 'Command sent successfully.']);
    }






    // Authentication method
    public function login(Request $request)
    {
        $credentials = $request->only('email', 'password');

        if (Auth::attempt($credentials)) {
            $token = $request->user()->createToken('auth_token')->plainTextToken;

            return response()->json([
                'token' => $token,
                'user' => Auth::user(),
            ]);
        }

        return response()->json(['message' => 'Invalid credentials'], 401);
    }

    // Handle device registration
    public function registerDevice(Request $request)
    {
        $validated = $request->validate([
            'remote_richbot_id' => 'required|string|max:64',
            'name' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:255',
        ]);

        $name = ($validated['name'] ?? '') ?: 'Browser kiosk';
        $location = $validated['location'] ?? null;
        $device = RemoteRichbot::where('remote_richbot_id', $validated['remote_richbot_id'])->first();
        if ($device && ! app(RemoteRichbotAccess::class)->canClaim($request->user(), $device)) {
            return response()->json(['message' => 'This device id belongs to another account.'], 403);
        }
        if (! $device && $request->user()) {
            $device = RemoteRichbot::query()
                ->where('user_id', $request->user()->id)
                ->where('name', $name)
                ->when($location, fn ($query) => $query->where('location', $location))
                ->orderByDesc('last_seen')
                ->first();
        }

        if ($device) {
            $device->last_seen = now();
            $device->status = 'online';
            if (! $device->user_id && $request->user()) {
                $device->user_id = $request->user()->id;
            }
            $device->save();

            return response()->json([
                'message' => 'Device updated',
                'device' => $device,
            ]);
        }

        $device = RemoteRichbot::create([
            'remote_richbot_id' => $validated['remote_richbot_id'],
            'name' => $name,
            'location' => $validated['location'] ?? null,
            'status' => 'online',
            'user_id' => $request->user()?->id,
            'last_seen' => now(),
        ]);

        return response()->json([
            'message' => 'Device registered successfully',
            'device' => $device,
        ], 201);
    }

    /**
     * A headless device with no account enrolls itself. It gets an id, a secret it keeps,
     * and a pairing code someone types on /app/remote-richbots to claim it.
     */
    public function enroll(Request $request)
    {
        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'platform' => 'nullable|string|max:100',
            'version' => 'nullable|string|max:50',
            'hostname' => 'nullable|string|max:100',
        ]);

        // Devices that enrolled but were never claimed or seen again are dropped after a week.
        RemoteRichbot::query()
            ->whereNull('user_id')
            ->whereNotNull('device_secret_hash')
            ->where('created_at', '<', now()->subDays(7))
            ->where(fn ($query) => $query->whereNull('last_seen')->orWhere('last_seen', '<', now()->subDay()))
            ->delete();

        $secret = Str::random(48);
        $device = RemoteRichbot::create([
            'remote_richbot_id' => (string) Str::uuid(),
            'device_secret_hash' => RemoteRichbotAccess::hashSecret($secret),
            'pairing_code' => $this->newPairingCode(),
            'name' => ($validated['name'] ?? '') ?: 'RichBot device',
            'status' => 'unclaimed',
            'client_info' => array_filter([
                'platform' => $validated['platform'] ?? null,
                'version' => $validated['version'] ?? null,
                'hostname' => $validated['hostname'] ?? null,
                'ip' => $request->ip(),
            ]),
        ]);

        Log::info('[RemoteRichbot] Device enrolled', ['device_id' => $device->remote_richbot_id, 'ip' => $request->ip()]);

        return response()->json([
            'device_id' => $device->remote_richbot_id,
            'device_secret' => $secret,
            'pairing_code' => RemoteRichbotAccess::formatPairingCode($device->pairing_code),
        ], 201);
    }

    /**
     * Claim a waiting headless device with its pairing code. Admins may claim it for another user.
     */
    public function claim(Request $request)
    {
        $validated = $request->validate([
            'pairing_code' => 'required|string|max:20',
            'name' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:255',
            'user_id' => 'nullable|integer|exists:users,id',
        ]);
        $access = app(RemoteRichbotAccess::class);
        $ownerId = $request->user()->id;
        if (! empty($validated['user_id']) && (int) $validated['user_id'] !== (int) $ownerId) {
            if (! $access->isDeviceAdmin($request->user())) {
                return response()->json(['message' => 'Only device admins can claim a device for someone else.'], 403);
            }
            $ownerId = (int) $validated['user_id'];
        }

        $code = RemoteRichbotAccess::normalizePairingCode($validated['pairing_code']);
        $device = $code === '' ? null : RemoteRichbot::query()
            ->whereNull('user_id')
            ->whereNotNull('device_secret_hash')
            ->where('pairing_code', $code)
            ->first();
        if (! $device) {
            return response()->json(['message' => 'No device is waiting with that code.'], 404);
        }

        $device->user_id = $ownerId;
        $device->claimed_at = now();
        $device->pairing_code = null;
        if (! empty($validated['name'])) {
            $device->name = $validated['name'];
        }
        if (array_key_exists('location', $validated)) {
            $device->location = $validated['location'];
        }
        if ($device->status === 'unclaimed') {
            $device->status = 'offline';
        }
        $device->save();

        // The websocket server pushes this to the device, which saves its new name and owner.
        $device->commands()->create([
            'remote_richbot_id' => $device->id,
            'richbot_id' => $device->id,
            'user_id' => $request->user()->id,
            'command' => 'configure',
            'parameters' => $access->deviceConfig($device),
            'status' => 'pending',
        ]);

        Log::info('[RemoteRichbot] Device claimed', ['device_id' => $device->remote_richbot_id, 'user_id' => $ownerId, 'by' => $request->user()->id]);

        return response()->json($device->makeHidden('user')->toArray() + ['owner' => $device->user?->name]);
    }

    /**
     * Text to speech for a claimed headless device, which has no user token.
     */
    public function deviceSpeech(Request $request)
    {
        $device = $this->authenticateDevice($request);
        if (! $device || ! $device->user_id) {
            return response()->json(['message' => 'Device not allowed'], 403);
        }
        $validated = $request->validate([
            'text' => 'required|string|max:1000',
            'voice' => 'sometimes|string|in:alloy,echo,fable,onyx,nova,shimmer',
        ]);

        try {
            $audio = app(\App\Services\OpenAIAssistant::class)->textToSpeech($validated['text'], $validated['voice'] ?? 'alloy', 'tts-1');
        } catch (\Throwable $e) {
            Log::warning('[RemoteRichbot] Device speech failed', ['device_id' => $device->remote_richbot_id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Text to speech failed'], 502);
        }

        return response($audio)->header('Content-Type', 'audio/mpeg');
    }

    private function authenticateDevice(Request $request): ?RemoteRichbot
    {
        return app(RemoteRichbotAccess::class)->deviceFromSecret(
            $request->header('X-Richbot-Device'),
            $request->header('X-Richbot-Secret'),
        );
    }

    private function newPairingCode(): string
    {
        // No 0/O or 1/I, so it can be read aloud and typed without mistakes.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (RemoteRichbot::query()->where('pairing_code', $code)->exists());

        return $code;
    }

    public function attachAssistant(Request $request, $id)
    {
        $richbot = $this->authorizeDevice(RemoteRichbot::findOrFail($id));
        $validated = $request->validate([
            'assistant_id' => 'nullable|integer|exists:assistants,id',
        ]);
        if (! empty($validated['assistant_id'])) {
            $assistant = Assistant::query()->find($validated['assistant_id']);
            if (app(AdminCaller::class)->isAdminAssistant((int) $assistant->id)
                || ! CatalogAccess::mayUseAssistant($request->user(), $assistant)) {
                return response()->json(['message' => 'You are not allowed to use this assistant.'], 403);
            }
        }
        $richbot->assistant_id = $validated['assistant_id'] ?: null;
        $richbot->save();
        $richbot->load('assistant:id,name');

        return response()->json($richbot);
    }

    public function updateSettings(Request $request, $id)
    {
        $richbot = $this->authorizeDevice(RemoteRichbot::findOrFail($id));
        $validated = $request->validate([
            'keyword_listen' => 'nullable|boolean',
            'name' => 'nullable|string|max:255',
            'location' => 'nullable|string|max:255',
            'recording' => 'sometimes|array',
            'recording.enabled' => 'sometimes|boolean',
            'recording.upload_audio' => 'sometimes|boolean',
            'recording.retention_days' => 'sometimes|integer|min:1|max:365',
            'recording.server_retention_days' => 'sometimes|integer|min:1|max:365',
        ]);
        $settings = is_array($richbot->settings) ? $richbot->settings : [];
        if (array_key_exists('keyword_listen', $validated)) {
            $settings['keyword_listen'] = (bool) $validated['keyword_listen'];
        }
        if (isset($validated['recording'])) {
            $settings['recording'] = array_merge(
                RemoteRichbotAccess::recordingSettings($richbot),
                $validated['recording'],
            );
        }
        $richbot->settings = $settings;
        if (! empty($validated['name'])) {
            $richbot->name = $validated['name'];
        }
        if (array_key_exists('location', $validated)) {
            $richbot->location = $validated['location'];
        }
        $richbot->save();

        // Headless devices take their settings from the server: push the change to them.
        if ($richbot->isHeadless() && $richbot->user_id) {
            $richbot->commands()->create([
                'remote_richbot_id' => $richbot->id,
                'richbot_id' => $richbot->id,
                'user_id' => $request->user()->id,
                'command' => 'configure',
                'parameters' => app(RemoteRichbotAccess::class)->deviceConfig($richbot),
                'status' => 'pending',
            ]);
        }

        return response()->json($richbot);
    }

    /**
     * A headless device posts one recorded speech segment: its live transcript first, then the
     * better archive transcript and the Opus audio. Both posts upsert the same row.
     */
    public function deviceRecording(Request $request)
    {
        $device = $this->authenticateDevice($request);
        if (! $device || ! $device->user_id) {
            return response()->json(['message' => 'Device not allowed'], 403);
        }
        $recording = RemoteRichbotAccess::recordingSettings($device);
        if (! $recording['enabled']) {
            return response()->json(['message' => 'Recording is off for this device'], 409);
        }
        $validated = $request->validate([
            'segment_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'started_at' => 'required|numeric|min:1600000000',
            'duration_ms' => 'required|integer|min:0|max:600000',
            'live_text' => 'nullable|string|max:20000',
            'text' => 'nullable|string|max:20000',
            'text_model' => 'nullable|string|max:64',
            'audio' => 'nullable|string|max:4000000',
        ]);

        $row = RemoteRichbotRecording::query()->firstOrNew([
            'remote_richbot_id' => $device->id,
            'segment_id' => $validated['segment_id'],
        ]);
        $row->started_at = \Illuminate\Support\Carbon::createFromTimestamp((float) $validated['started_at']);
        $row->duration_ms = $validated['duration_ms'];
        foreach (['live_text', 'text', 'text_model'] as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] !== null) {
                $row->{$field} = trim($validated[$field]);
            }
        }

        if (! empty($validated['audio']) && $recording['upload_audio']) {
            $audio = base64_decode($validated['audio'], true);
            if ($audio === false || ! str_starts_with($audio, 'OggS')) {
                return response()->json(['message' => 'audio must be base64 Ogg Opus'], 422);
            }
            $path = sprintf('remote-richbot-recordings/%d/%s/%s.ogg',
                $device->id, $row->started_at->format('Y-m-d'), $validated['segment_id']);
            Storage::disk('local')->put($path, $audio);
            $row->audio_path = $path;
            $row->audio_bytes = strlen($audio);
        }
        $row->save();

        return response()->json(['id' => $row->id, 'stored_audio' => $row->audio_path !== null], $row->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Recorded speech for one device: a day (or a search), newest first, plus a count per day.
     */
    public function recordings(Request $request, $id)
    {
        $richbot = $this->authorizeDevice(RemoteRichbot::findOrFail($id));
        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'q' => 'nullable|string|max:200',
            'tz' => 'nullable|timezone',
        ]);
        $tz = $validated['tz'] ?? 'America/Chicago';

        $query = $richbot->recordings()->orderByDesc('started_at');
        if (! empty($validated['q'])) {
            $like = '%'.addcslashes($validated['q'], '%_\\').'%';
            $query->where(fn ($q) => $q->where('text', 'like', $like)->orWhere('live_text', 'like', $like));
        } else {
            $day = \Illuminate\Support\Carbon::parse($validated['date'] ?? now($tz)->toDateString(), $tz);
            $query->whereBetween('started_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()]);
        }

        $days = $richbot->recordings()
            ->where('started_at', '>=', now()->subDays(400))
            ->pluck('started_at')
            ->countBy(fn ($at) => $at->copy()->setTimezone($tz)->toDateString())
            ->sortKeysDesc();

        return response()->json([
            'recording' => RemoteRichbotAccess::recordingSettings($richbot),
            'days' => $days,
            'recordings' => $query->limit(500)->get(),
        ]);
    }

    public function recordingAudio($id, RemoteRichbotRecording $recording)
    {
        $richbot = $this->authorizeDevice(RemoteRichbot::findOrFail($id));
        if ($recording->remote_richbot_id !== $richbot->id || ! $recording->audio_path
            || ! Storage::disk('local')->exists($recording->audio_path)) {
            abort(404);
        }

        return Storage::disk('local')->response($recording->audio_path, $recording->segment_id.'.ogg', [
            'Content-Type' => 'audio/ogg',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function destroyRecording($id, RemoteRichbotRecording $recording)
    {
        $richbot = $this->authorizeDevice(RemoteRichbot::findOrFail($id));
        if ($recording->remote_richbot_id !== $richbot->id) {
            abort(404);
        }
        if ($recording->audio_path) {
            Storage::disk('local')->delete($recording->audio_path);
        }
        $recording->delete();

        return response()->json(['deleted' => true]);
    }

    // Poll for commands
    public function pollCommands($remote_richbot_id)
    {
        $device = RemoteRichbot::where('remote_richbot_id', $remote_richbot_id)->first();

        if (! $device || ! $this->canUseDevice($device)) {
            return response()->json([
                'message' => 'Device not found',
                'status' => 'unknown_id',
                'commands' => [],
            ]);
        }

        $commands = Command::where('remote_richbot_id', $device->id)
            ->where('status', 'pending')
            ->get();

        $device->last_seen = now();
        if ($device->status === 'offline' || $device->status === 'new') {
            $device->status = 'online';
        }
        $device->save();

        return response()->json(['commands' => $commands,'status'=>'success']);
    }

    // Upload media
    public function uploadMedia(Request $request, $remote_richbot_id)
    {
        $device = RemoteRichbot::where('remote_richbot_id', $remote_richbot_id)->first();

        if (! $device || ! $this->canUseDevice($device)) {
            return response()->json(['message' => 'Device not found','status'=>'fail'], 404);
        }

        // Files land on the public disk, so only accept real images and audio.
        $request->validate([
            'image' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:10240',
            'audio' => 'nullable|file|mimes:mp3,wav,ogg,oga,webm,m4a,aac|max:20480',
        ]);

        if ($request->hasFile('image')) {
            $path = str_replace('public/', '', $request->file('image')->store('public/media/images'));
            $device->media()->create([
                'type' => 'image',
                'user_id' => $request->user()->id,
                'file_path' => $path,
            ]);
            // Media triggers are not evaluated yet (they were a stub that never fired).
        }

        if ($request->hasFile('audio')) {
            $path = str_replace('public/', '', $request->file('audio')->store('public/media/audio'));
            $device->media()->create([
                'type' => 'audio',
                'user_id' => $request->user()->id,
                'file_path' => $path,
            ]);
        }

        return response()->json(['message' => 'Media uploaded successfully'], 201);
    }

    // Receive events from device
    public function receiveEvent(Request $request, $remote_richbot_id)
    {
        $device = RemoteRichbot::where('remote_richbot_id', $remote_richbot_id)->first();

        if (! $device || ! $this->canUseDevice($device)) {
            return response()->json(['message' => 'Device not found'], 404);
        }

        $validated = $request->validate([
            'event_type' => 'required|string|max:100',
            'details' => 'nullable|array',
        ]);

        Event::create([
            'remote_richbot_id' => $device->id,
            'event_type' => $validated['event_type'],
            'details' => $validated['details'],
        ]);

        return response()->json(['message' => 'Event recorded successfully'], 201);
    }










    private function canUseDevice(?RemoteRichbot $device): bool
    {
        return app(RemoteRichbotAccess::class)->canUse(auth()->user(), $device);
    }

    /**
     * Owner or device admin only. Others get 404 so device ids do not leak.
     */
    private function authorizeDevice(?RemoteRichbot $device): RemoteRichbot
    {
        if (! $this->canUseDevice($device)) {
            abort(404);
        }

        return $device;
    }

    /**
     * Analyze the image using Ollama LLava LLM or another service.
     *
     * @param string $imageData
     * @param string $model
     * @param string $prompt
     * @param array $options
     * @param bool $stream
     * @return array
     */
    private function analyzeImage($imageData, $model, $prompt, $options, $stream)
    {
        // Example: Integrate with Ollama LLava LLM API
        // Replace with actual API integration as needed

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . config('services.ollama.token'), // Ensure you set this in .env and config/services.php
                'Content-Type'  => 'application/json',
            ])->post(config('services.ollama.endpoint'), [
                'model'      => $model,
                'prompt'     => $prompt,
                'image_data' => base64_encode($imageData), // Depending on Ollama's API requirements
                'options'    => $options,
                'stream'     => $stream,
            ]);

            if ($response->successful()) {
                return $response->json();
            } else {
                Log::error('Ollama API Error:', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return [];
            }
        } catch (\Exception $e) {
            Log::error('Exception during image analysis:', [
                'message' => $e->getMessage(),
            ]);
            return [];
        }
    }

}
