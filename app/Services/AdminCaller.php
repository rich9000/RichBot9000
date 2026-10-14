<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\PhoneNumber;
use App\Models\User;
use App\Support\BackgroundArtisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Twilio\Rest\Client as TwilioClient;

/**
 * Phone admin mode.
 *
 * A caller who says they are the admin is never trusted on their word.
 * - verify(): the inbound number matches an admin's phone_number on file and the
 *   carrier attested it (STIR/SHAKEN "A") → switch the call to the admin assistant.
 * - Otherwise requestCallback(): hang up and call the number on file back with the
 *   admin assistant. Only the real phone can answer that call.
 */
class AdminCaller
{
    public const ATTESTED = 'TN-Validation-Passed-A';

    /**
     * @return array<string, mixed>
     */
    public function verify(?Conversation $conversation): array
    {
        $assistant = $this->adminAssistant();
        if (! $conversation || ! $assistant || $this->admins() === []) {
            return [
                'success' => false,
                'admin_mode' => false,
                'message' => 'Admin mode is not set up on this line. Stay in normal mode.',
            ];
        }

        $number = $this->callerNumber($conversation);
        $admin = $number ? $this->adminForNumber($number) : null;
        $attested = $this->attested($conversation);
        // A call we placed to the admin's number on file is as good as a callback.
        $dialed = $this->dialedNumber($conversation);
        $dialedAdmin = $dialed ? $this->adminForNumber($dialed) : null;

        Log::info('[AdminCaller] verify', [
            'conversation_id' => $conversation->id,
            'matched_admin' => $admin?->id,
            'attested' => $attested,
            'dialed_admin' => $dialedAdmin?->id,
        ]);

        $method = null;
        if ($dialedAdmin) {
            $admin = $dialedAdmin;
            $method = 'dialed_number_on_file';
        } elseif ($admin && $attested && config('services.admin_caller.trust_attested')) {
            $method = 'caller_id';
        }

        if ($admin && $method) {
            $this->remember($conversation, 'admin_verified', [
                'user_id' => $admin->id,
                'method' => $method,
                'at' => now()->toIso8601String(),
            ]);

            return [
                'success' => true,
                'admin_mode' => true,
                'message' => 'Verified. Admin mode is on. Greet '.$admin->name.' and ask what they need.',
                'data' => [
                    'admin_mode' => true,
                    'switch_assistant_id' => $assistant->id,
                    'admin_user_id' => $admin->id,
                ],
            ];
        }

        return [
            'success' => true,
            'admin_mode' => false,
            'needs_callback' => true,
            'message' => 'Not verified on this call. Say: "OK, but I have to call you back at the number on file, in case the caller ID is spoofed." Then call admin_callback, say goodbye, and end the call. Do not switch modes and do not say whose number is on file.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function requestCallback(?Conversation $conversation, string $reason = ''): array
    {
        $assistant = $this->adminAssistant();
        $admin = $this->callbackAdmin($conversation);
        if (! $assistant || ! $admin) {
            return ['success' => false, 'message' => 'Admin callback is not set up on this line.'];
        }
        $phone = $this->formatted($admin->phone_number ?: $admin->phone);
        if (! $phone) {
            return ['success' => false, 'message' => 'There is no phone number on file to call back.'];
        }

        $cooldown = max(1, (int) config('services.admin_caller.callback_cooldown_minutes', 3));
        if (! Cache::add('admin-callback:'.$admin->id, true, now()->addMinutes($cooldown))) {
            return [
                'success' => true,
                'already_scheduled' => true,
                'message' => 'A callback to the number on file is already on its way. Say goodbye and end the call.',
            ];
        }

        $ownerId = $conversation?->user_id ?: $conversation?->conversationPath?->user_id ?: $assistant->user_id;
        $from = $this->dialedLine($conversation);
        $reason = trim($reason);

        $callback = Conversation::create([
            'id' => (string) Str::uuid(),
            'title' => 'Admin callback · '.$admin->name,
            'user_id' => $ownerId,
            'type' => 'phone_call',
            'status' => 'active',
            'assistant_id' => $assistant->id,
            'prompt' => 'You are calling '.$admin->name.' back at the number on file after a call to this line.'
                .($reason !== '' ? ' They wanted: '.$reason.'.' : '')
                .' The admin is verified. Admin mode is on.',
            'path_state' => [
                'admin_callback' => [
                    'token' => Str::random(40),
                    'admin_user_id' => $admin->id,
                    'from_conversation_id' => $conversation?->id,
                    'reason' => $reason,
                    'from_number' => $from,
                    'to_number' => $phone,
                    'call_sid' => null,
                    'answered' => false,
                    'requested_at' => now()->toIso8601String(),
                ],
                'admin_verified' => [
                    'user_id' => $admin->id,
                    'method' => 'callback',
                ],
            ],
        ]);
        $callback->room = (string) $callback->id;
        $callback->save();

        if ($conversation) {
            $this->remember($conversation, 'admin_callback_requested', [
                'callback_conversation_id' => $callback->id,
                'at' => now()->toIso8601String(),
            ]);
        }

        $delay = max(0, (int) config('services.admin_caller.callback_delay_seconds', 20));
        if (! app()->runningUnitTests()) {
            BackgroundArtisan::start('admin_callback_'.$callback->id, [
                'admin-callback:place',
                (string) $callback->id,
                '--delay='.$delay,
            ]);
        }

        return [
            'success' => true,
            'message' => 'Callback scheduled in about '.$delay.' seconds to the number on file. Say: "I will call you right back at the number on file." Then say goodbye and end the call so the line is free.',
            'data' => ['callback_conversation_id' => $callback->id, 'delay_seconds' => $delay],
        ];
    }

    /**
     * Place the scheduled callback. Returns the Twilio call SID.
     */
    public function placeCallback(Conversation $callback): ?string
    {
        $state = is_array($callback->path_state) ? $callback->path_state : [];
        $row = $state['admin_callback'] ?? null;
        if (! is_array($row) || ! empty($row['call_sid']) || ! empty($row['answered'])) {
            return null;
        }

        $url = rtrim((string) config('app.url'), '/').'/api/admin-callback/'.$callback->id.'/answer?token='.urlencode((string) $row['token']);
        $client = new TwilioClient(config('services.twilio.sid'), config('services.twilio.token'));
        $call = $client->calls->create(
            (string) $row['to_number'],
            (string) ($row['from_number'] ?: PhoneNumber::twilioCallerId()),
            ['url' => $url, 'method' => 'POST', 'timeout' => 30]
        );

        $callback->refresh();
        $state = is_array($callback->path_state) ? $callback->path_state : [];
        $state['admin_callback']['call_sid'] = $call->sid;
        $callback->path_state = $state;
        $callback->save();

        return $call->sid;
    }

    /**
     * Twilio answered the callback. Returns TwiML.
     *
     * @param  array<string, mixed>  $twilio
     */
    public function answer(?Conversation $callback, string $token, array $twilio): string
    {
        $state = $callback && is_array($callback->path_state) ? $callback->path_state : [];
        $row = $state['admin_callback'] ?? null;
        $callSid = (string) ($twilio['CallSid'] ?? '');
        $valid = is_array($row)
            && $token !== ''
            && hash_equals((string) ($row['token'] ?? ''), $token)
            && empty($row['answered'])
            && $callSid !== ''
            && (empty($row['call_sid']) || hash_equals((string) $row['call_sid'], $callSid));
        $assistant = $this->adminAssistant();

        $twiml = new \Twilio\TwiML\VoiceResponse();
        if (! $valid || ! $assistant) {
            Log::warning('[AdminCaller] Callback answer refused', ['conversation_id' => $callback?->id]);
            $twiml->say('Sorry, this call has expired. Goodbye.');
            $twiml->hangup();

            return (string) $twiml;
        }

        $state['admin_callback']['answered'] = true;
        $state['admin_callback']['call_sid'] = $callSid;
        $state['twilio_call'] = [
            'CallSid' => $callSid,
            'From' => $twilio['From'] ?? null,
            'To' => $twilio['To'] ?? null,
            'Direction' => $twilio['Direction'] ?? 'outbound-api',
        ];
        $callback->path_state = $state;
        $callback->save();

        $room = (string) $callback->room ?: (string) $callback->id;
        $arguments = ['bare:assistant-v2', $room, (string) $assistant->id, '--conversation_id='.$callback->id];
        if ($callback->user_id) {
            $arguments[] = '--user_id='.$callback->user_id;
        }
        $arguments[] = '--second-delay=0';
        if (! app()->runningUnitTests()) {
            BackgroundArtisan::start('assistant_'.$room, $arguments);
        }

        $connect = $twiml->connect();
        $connect->stream([
            'url' => sprintf('wss://%s:%s/twilio/%s/%s', config('app.domain'), config('app.ws_port_alt'), $room, $callSid),
        ]);

        return (string) $twiml;
    }

    public function callerNumber(Conversation $conversation): ?string
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $call = $state['twilio_call'] ?? $state['sip_call'] ?? null;
        if (! is_array($call)) {
            return null;
        }
        $direction = strtolower((string) ($call['Direction'] ?? 'inbound'));
        if (! str_starts_with($direction, 'inbound')) {
            return null;
        }
        $from = (string) ($call['From'] ?? '');

        return $this->digits($from) !== '' ? $from : null;
    }

    /**
     * The number this system dialed, for calls we placed (Twilio "outbound-api").
     */
    public function dialedNumber(Conversation $conversation): ?string
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $call = $state['twilio_call'] ?? null;
        if (! is_array($call)) {
            return null;
        }
        $direction = strtolower((string) ($call['Direction'] ?? ''));
        if ($direction !== 'outbound-api') {
            return null;
        }
        $to = (string) ($call['To'] ?? '');

        return $this->digits($to) !== '' ? $to : null;
    }

    public function attested(Conversation $conversation): bool
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];

        return ($state['twilio_call']['StirVerstat'] ?? null) === self::ATTESTED;
    }

    /**
     * Switch a verified call to another admin mode (lean, business, builder, content).
     *
     * @return array<string, mixed>
     */
    public function switchMode(?Conversation $conversation, string $mode): array
    {
        if (! $conversation) {
            return ['success' => false, 'admin_mode' => false, 'message' => 'No call to switch.'];
        }
        $conversation->refresh();
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        if (empty($state['admin_verified']['user_id'])) {
            return [
                'success' => false,
                'admin_mode' => false,
                'message' => 'This call is not verified as the admin. Call verify_admin_caller first.',
            ];
        }
        $modes = $this->modes();
        $mode = strtolower(trim($mode));
        $assistant = isset($modes[$mode]) ? Assistant::query()->find($modes[$mode]) : null;
        if (! $assistant) {
            return [
                'success' => false,
                'admin_mode' => true,
                'message' => 'Unknown mode. Pick one of: '.implode(', ', array_keys($modes)).'.',
            ];
        }

        Log::info('[AdminCaller] switch mode', ['conversation_id' => $conversation->id, 'mode' => $mode, 'assistant_id' => $assistant->id]);

        return [
            'success' => true,
            'admin_mode' => true,
            'message' => 'Switched to '.$mode.' mode. Say so in a few words and ask what they need.',
            'data' => [
                'admin_mode' => true,
                'switch_assistant_id' => $assistant->id,
                'mode' => $mode,
            ],
        ];
    }

    /**
     * @return array<string, int> mode name => assistant id, including the default admin assistant.
     */
    public function modes(): array
    {
        $modes = array_map('intval', (array) config('services.admin_caller.modes', []));
        $default = (int) config('services.admin_caller.assistant_id');
        if ($default && ! in_array($default, $modes, true)) {
            $modes['admin'] = $default;
        }

        return $modes;
    }

    public function isAdminAssistant(int $assistantId): bool
    {
        return $assistantId > 0 && in_array($assistantId, $this->modes(), true);
    }

    public function adminAssistant(): ?Assistant
    {
        $id = config('services.admin_caller.assistant_id');

        return $id ? Assistant::query()->find($id) : null;
    }

    /**
     * @return array<int, User>
     */
    public function admins(): array
    {
        $ids = (array) config('services.admin_caller.user_ids', []);

        return $ids === [] ? [] : User::query()->whereIn('id', $ids)->get()->all();
    }

    public function adminForNumber(string $number): ?User
    {
        $want = $this->last10($number);
        if ($want === '') {
            return null;
        }
        foreach ($this->admins() as $admin) {
            foreach ([$admin->phone_number, $admin->phone] as $onFile) {
                if ($onFile && $this->last10((string) $onFile) === $want) {
                    return $admin;
                }
            }
        }

        return null;
    }

    /**
     * The admin to call back: the one whose number called, else the only admin.
     * Never a number the caller says out loud.
     */
    private function callbackAdmin(?Conversation $conversation): ?User
    {
        $number = $conversation ? $this->callerNumber($conversation) : null;
        if ($number && ($admin = $this->adminForNumber($number))) {
            return $admin;
        }
        $admins = $this->admins();

        return count($admins) === 1 ? $admins[0] : null;
    }

    private function dialedLine(?Conversation $conversation): ?string
    {
        $state = $conversation && is_array($conversation->path_state) ? $conversation->path_state : [];
        $call = $state['twilio_call'] ?? [];
        $direction = strtolower((string) ($call['Direction'] ?? 'inbound'));

        return str_starts_with($direction, 'inbound') ? $this->formatted($call['To'] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function remember(Conversation $conversation, string $key, array $value): void
    {
        $conversation->refresh();
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $state[$key] = $value;
        $conversation->path_state = $state;
        $conversation->save();
    }

    private function formatted(?string $number): ?string
    {
        $digits = $this->digits($number);
        if (strlen($digits) === 10) {
            return '+1'.$digits;
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            return '+'.$digits;
        }

        return null;
    }

    private function digits(?string $number): string
    {
        return preg_replace('/\D+/', '', (string) $number) ?? '';
    }

    private function last10(string $number): string
    {
        $digits = $this->digits($number);

        return strlen($digits) >= 10 ? substr($digits, -10) : '';
    }
}
