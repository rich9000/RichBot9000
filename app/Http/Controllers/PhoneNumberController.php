<?php

namespace App\Http\Controllers;

use App\Models\ConversationPath;
use App\Models\PhoneNumber;
use App\Services\ConversationPathInboundService;
use App\Services\PhoneNumberProbe;
use App\Services\Twilio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PhoneNumberController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $pick = $request->boolean('pick');
        if (! $user?->isAdmin() && ! $pick) {
            abort(403, 'Admin required.');
        }
        $query = PhoneNumber::query()->with('user:id,name,email')->orderBy('name');

        if ($pick || ! $user->isAdmin()) {
            $query->selectable($user);
        }
        if ($request->filled('direction')) {
            $query->forDirection((string) $request->query('direction'));
        }
        if ($request->filled('provider')) {
            $query->where('provider', (string) $request->query('provider'));
        }

        return response()->json($query->get()->map(fn (PhoneNumber $row) => $row->toListArray())->values());
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);
        $validated = $this->validateRow($request);
        $row = new PhoneNumber($this->attributes($request, $validated));
        $this->applySecret($row, $request, true);
        $row->save();

        return response()->json($row->fresh('user')->toListArray(), 201);
    }

    public function update(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);
        $validated = $this->validateRow($request, $phoneNumber);
        $phoneNumber->fill($this->attributes($request, $validated, $phoneNumber));
        $this->applySecret($phoneNumber, $request, false);
        $phoneNumber->save();

        return response()->json($phoneNumber->fresh('user')->toListArray());
    }

    public function show(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json($this->present($phoneNumber));
    }

    public function assign(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);
        $validated = $request->validate([
            'conversation_path_id' => 'required|integer|exists:conversation_paths,id',
            'role' => 'required|in:inbound,outbound',
        ]);
        $this->assertRole($phoneNumber, $validated['role']);
        $path = ConversationPath::query()->findOrFail($validated['conversation_path_id']);
        app(ConversationPathInboundService::class)->assignLine($path, $phoneNumber, $validated['role']);

        return response()->json($this->present($phoneNumber));
    }

    public function unassign(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);
        $validated = $request->validate([
            'conversation_path_id' => 'required|integer|exists:conversation_paths,id',
            'role' => 'required|in:inbound,outbound',
        ]);
        $path = ConversationPath::query()->findOrFail($validated['conversation_path_id']);
        app(ConversationPathInboundService::class)->unassignLine($path, $phoneNumber, $validated['role']);

        return response()->json($this->present($phoneNumber));
    }

    public function setActive(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);
        $phoneNumber->is_active = $request->boolean('is_active');
        $phoneNumber->save();

        return response()->json($this->present($phoneNumber));
    }

    public function setDefault(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);
        $phoneNumber->is_default = $request->boolean('is_default');
        $phoneNumber->save();

        return response()->json($this->present($phoneNumber));
    }

    public function test(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);

        return response()->json(app(PhoneNumberProbe::class)->run($phoneNumber));
    }

    public function destroy(Request $request, PhoneNumber $phoneNumber): JsonResponse
    {
        $this->ensureAdmin($request);
        $phoneNumber->delete();

        return response()->json(['message' => 'Phone number deleted']);
    }

    private function present(PhoneNumber $phoneNumber): array
    {
        return array_merge($phoneNumber->load('user:id,name,email')->toListArray(), [
            'assignments' => app(ConversationPathInboundService::class)->assignmentsFor($phoneNumber),
        ]);
    }

    private function assertRole(PhoneNumber $phoneNumber, string $role): void
    {
        $allowed = $role === 'outbound' ? $phoneNumber->allowsOutbound() : $phoneNumber->allowsInbound();
        if (! $allowed) {
            abort(422, 'This number is not marked for '.$role.'.');
        }
    }

    private function ensureAdmin(Request $request): void
    {
        if (! $request->user()?->isAdmin()) {
            abort(403, 'Only an admin can change phone numbers.');
        }
    }

    private function validateRow(Request $request, ?PhoneNumber $existing = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'number' => [
                'required',
                'string',
                'max:64',
                Rule::unique('phone_numbers', 'number')
                    ->where(fn ($query) => $query->where('provider', $request->input('provider')))
                    ->ignore($existing?->id),
            ],
            'provider' => 'required|in:twilio,sip_max_uc',
            'direction' => 'required|in:inbound,outbound,both',
            'access' => 'required|in:system,private,public',
            'user_id' => 'nullable|integer|exists:users,id',
            'is_default' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'description' => 'nullable|string',
            'secret' => 'nullable|string|max:500',
            'clear_secret' => 'nullable|boolean',
            'settings' => 'nullable|array',
        ]);
    }

    private function attributes(Request $request, array $validated, ?PhoneNumber $existing = null): array
    {
        $access = $validated['access'];
        $userId = $access === PhoneNumber::ACCESS_SYSTEM
            ? null
            : ($validated['user_id'] ?? $existing?->user_id);
        if ($access === PhoneNumber::ACCESS_PRIVATE && ! $userId) {
            abort(422, 'A private number needs an owner.');
        }

        $provider = $validated['provider'];
        $settings = $this->settingsFor($provider, $validated['settings'] ?? []);
        $e164 = null;
        if ($provider === PhoneNumber::PROVIDER_TWILIO) {
            $e164 = Twilio::formatPhoneNumber($validated['number']);
        } elseif (! empty($settings['public_did'])) {
            $e164 = Twilio::formatPhoneNumber($settings['public_did']);
        }

        return [
            'user_id' => $userId,
            'access' => $access,
            'provider' => $provider,
            'direction' => $validated['direction'],
            'name' => $validated['name'],
            'number' => trim($validated['number']),
            'e164' => $e164,
            'is_default' => $request->boolean('is_default'),
            'is_active' => $request->boolean('is_active', true),
            'description' => $validated['description'] ?? null,
            'settings' => $settings,
        ];
    }

    private function settingsFor(string $provider, array $settings): array
    {
        if ($provider === PhoneNumber::PROVIDER_SIP_MAX_UC) {
            $expires = (int) ($settings['expires'] ?? 3600);

            return [
                'host' => trim((string) ($settings['host'] ?? '')),
                'port' => (int) ($settings['port'] ?? 5060) ?: 5060,
                'transport' => in_array(($settings['transport'] ?? 'tcp'), ['tcp', 'udp'], true)
                    ? $settings['transport']
                    : 'tcp',
                'username' => trim((string) ($settings['username'] ?? '')),
                'realm' => trim((string) ($settings['realm'] ?? '')),
                'contact_port' => (int) ($settings['contact_port'] ?? 5070) ?: 5070,
                'expires' => max(3600, $expires),
                'public_did' => trim((string) ($settings['public_did'] ?? '')),
                'qop' => 'auth',
                'digest' => 'MD5',
            ];
        }

        return [
            'account_sid' => trim((string) ($settings['account_sid'] ?? '')),
            'voice_url' => trim((string) ($settings['voice_url'] ?? '')),
        ];
    }

    private function applySecret(PhoneNumber $row, Request $request, bool $creating): void
    {
        if ($request->boolean('clear_secret')) {
            $row->secret = null;

            return;
        }
        $secret = $request->input('secret');
        if (is_string($secret) && $secret !== '') {
            $row->secret = $secret;

            return;
        }
        if ($creating) {
            $row->secret = null;
        }
    }
}
