<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

class TeleprompterRoomService
{
    public const CODE_LENGTH = 6;

    public const TTL_HOURS = 8;

    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * @return array{code: string, ticket: string, room: string, role: string, name: string}
     */
    public function createRoom(int $userId, bool $refresh = false, ?string $name = null, ?string $replaceCode = null): array
    {
        if ($refresh) {
            if ($replaceCode) {
                $this->forgetCode($this->normalizeCode($replaceCode), $userId);
            } else {
                $this->forgetUserSessions($userId);
            }
        }

        $code = $this->mintUniqueCode();
        $room = 'tp_'.$code;
        $label = $this->clipName($name);
        $ttl = now()->addHours(self::TTL_HOURS);
        Cache::put($this->codeKey($code), [
            'room' => $room,
            'user_id' => $userId,
            'name' => $label,
            'host_online' => true,
            'index' => 0,
            'total' => 0,
        ], $ttl);
        $this->rememberSession($userId, $code);

        return $this->issueTicket($code, $room, 'host', $userId, $label);
    }

    /**
     * @return array{code: string, ticket: string, room: string, role: string, name: string}
     */
    public function join(string $code, int $userId): array
    {
        $code = $this->normalizeCode($code);
        if ($code === '' || strlen($code) !== self::CODE_LENGTH) {
            throw new RuntimeException('Enter a valid control code.');
        }

        $payload = Cache::get($this->codeKey($code));
        if (! is_array($payload) || empty($payload['room']) || (int) ($payload['user_id'] ?? 0) !== $userId) {
            throw new RuntimeException('That control code is not active.');
        }

        return $this->issueTicket(
            $code,
            (string) $payload['room'],
            'control',
            $userId,
            $this->clipName($payload['name'] ?? null)
        );
    }

    /**
     * @return list<array{code: string, room: string, name: string, host_online: bool, index: int, total: int}>
     */
    public function listForUser(int $userId): array
    {
        $out = [];
        foreach ($this->sessionCodes($userId) as $code) {
            $payload = Cache::get($this->codeKey($code));
            if (! is_array($payload) || empty($payload['room'])) {
                continue;
            }
            $out[] = [
                'code' => $code,
                'room' => (string) $payload['room'],
                'name' => $this->clipName($payload['name'] ?? null),
                'host_online' => (bool) ($payload['host_online'] ?? false),
                'index' => (int) ($payload['index'] ?? 0),
                'total' => (int) ($payload['total'] ?? 0),
            ];
        }

        usort($out, function ($a, $b) {
            if ($a['host_online'] !== $b['host_online']) {
                return $a['host_online'] ? -1 : 1;
            }

            return strcmp($a['code'], $b['code']);
        });

        return $out;
    }

    public function markHostOnline(string $code): void
    {
        $this->patchCode($code, ['host_online' => true]);
    }

    public function markHostOffline(string $code): void
    {
        $this->patchCode($code, ['host_online' => false]);
    }

    public function updateState(string $code, ?int $index = null, ?int $total = null, ?string $name = null): void
    {
        $patch = [];
        if ($index !== null) {
            $patch['index'] = $index;
        }
        if ($total !== null) {
            $patch['total'] = $total;
        }
        if ($name !== null) {
            $patch['name'] = $this->clipName($name);
        }
        if ($patch) {
            $this->patchCode($code, $patch);
        }
    }

    /**
     * @return array{room: string, role: string, code: string, user_id: int|null}|null
     */
    public function ticketPayload(string $ticket): ?array
    {
        $payload = Cache::get($this->ticketKey($ticket));
        if (! is_array($payload) || empty($payload['room']) || empty($payload['role'])) {
            return null;
        }

        return [
            'room' => (string) $payload['room'],
            'role' => (string) $payload['role'],
            'code' => (string) ($payload['code'] ?? ''),
            'user_id' => isset($payload['user_id']) ? (int) $payload['user_id'] : null,
        ];
    }

    public function normalizeCode(?string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $code));
    }

    public function mintCode(): string
    {
        $alphabet = self::ALPHABET;
        $max = strlen($alphabet) - 1;
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $code;
    }

    public function clipName(?string $name): string
    {
        $label = trim((string) $name);
        if ($label === '') {
            return 'Teleprompter';
        }

        return mb_substr($label, 0, 80);
    }

    private function mintUniqueCode(): string
    {
        for ($attempt = 0; $attempt < 16; $attempt++) {
            $code = $this->mintCode();
            if (! Cache::has($this->codeKey($code))) {
                return $code;
            }
        }

        throw new RuntimeException('Could not create a control code.');
    }

    /**
     * @return array{code: string, ticket: string, room: string, role: string, name: string}
     */
    private function issueTicket(string $code, string $room, string $role, ?int $userId, string $name = 'Teleprompter'): array
    {
        $ticket = Str::random(48);
        Cache::put($this->ticketKey($ticket), [
            'room' => $room,
            'role' => $role,
            'code' => $code,
            'user_id' => $userId,
        ], now()->addHours(self::TTL_HOURS));

        return [
            'code' => $code,
            'ticket' => $ticket,
            'room' => $room,
            'role' => $role,
            'name' => $name,
        ];
    }

    /**
     * @param  array<string, mixed>  $patch
     */
    private function patchCode(string $code, array $patch): void
    {
        $code = $this->normalizeCode($code);
        if ($code === '') {
            return;
        }
        $payload = Cache::get($this->codeKey($code));
        if (! is_array($payload)) {
            return;
        }
        Cache::put($this->codeKey($code), array_merge($payload, $patch), now()->addHours(self::TTL_HOURS));
    }

    /**
     * @return list<string>
     */
    private function sessionCodes(int $userId): array
    {
        $codes = Cache::get($this->userSessionsKey($userId), []);
        if (! is_array($codes)) {
            return [];
        }

        return array_values(array_unique(array_filter($codes, fn ($code) => is_string($code) && $code !== '')));
    }

    private function rememberSession(int $userId, string $code): void
    {
        $codes = $this->sessionCodes($userId);
        if (! in_array($code, $codes, true)) {
            $codes[] = $code;
        }
        Cache::put($this->userSessionsKey($userId), $codes, now()->addHours(self::TTL_HOURS));
    }

    private function forgetCode(string $code, ?int $userId = null): void
    {
        if ($code === '') {
            return;
        }
        $payload = Cache::get($this->codeKey($code));
        $ownerId = $userId ?? (int) (is_array($payload) ? ($payload['user_id'] ?? 0) : 0);
        Cache::forget($this->codeKey($code));
        if ($ownerId) {
            $codes = array_values(array_filter(
                $this->sessionCodes($ownerId),
                fn ($item) => $item !== $code
            ));
            Cache::put($this->userSessionsKey($ownerId), $codes, now()->addHours(self::TTL_HOURS));
        }
    }

    private function forgetUserSessions(int $userId): void
    {
        foreach ($this->sessionCodes($userId) as $code) {
            Cache::forget($this->codeKey($code));
        }
        Cache::forget($this->userSessionsKey($userId));
        Cache::forget($this->userKey($userId));
    }

    private function userKey(int $userId): string
    {
        return 'teleprompter_user:'.$userId;
    }

    private function userSessionsKey(int $userId): string
    {
        return 'teleprompter_user_sessions:'.$userId;
    }

    private function codeKey(string $code): string
    {
        return 'teleprompter_code:'.$code;
    }

    private function ticketKey(string $ticket): string
    {
        return 'teleprompter_ticket:'.$ticket;
    }
}
