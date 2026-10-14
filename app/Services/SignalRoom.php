<?php

namespace App\Services;

use App\Support\SignalRoomGuard;
use RuntimeException;

class SignalRoom
{
    public function allows(?string $groupId, ?string $groupName): bool
    {
        $blocked = config('signal.blocked_group_names', []);
        if (SignalRoomGuard::allows(
            $groupId,
            $groupName,
            (string) config('signal.group_id'),
            (string) config('signal.group_name'),
            $blocked
        )) {
            return true;
        }

        $server = \App\Models\SignalServer::query()
            ->where('group_id', (string) $groupId)
            ->where('status', 'active')
            ->first();
        if (! $server) {
            return false;
        }

        return SignalRoomGuard::allows($groupId, $groupName, $server->group_id, $server->group_name, $blocked);
    }

    public function socketPath(): string
    {
        return (string) config('signal.socket');
    }

    public function inboxPath(): string
    {
        return (string) config('signal.inbox');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function rpc(string $method, array $params = [], int $timeoutSeconds = 30): array
    {
        $socket = $this->socketPath();
        $fp = @stream_socket_client('unix://'.$socket, $errno, $errstr, 5);
        if (! $fp) {
            throw new RuntimeException('Signal room is not running ('.$errstr.').');
        }

        stream_set_timeout($fp, $timeoutSeconds);
        $id = random_int(1, 999999999);
        $payload = json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
        ], JSON_UNESCAPED_SLASHES);
        fwrite($fp, $payload."\n");

        $started = time();
        while (($line = fgets($fp)) !== false) {
            if (time() - $started > $timeoutSeconds) {
                break;
            }
            $decoded = json_decode($line, true);
            if (! is_array($decoded) || ($decoded['id'] ?? null) !== $id) {
                continue;
            }
            fclose($fp);
            if (isset($decoded['error'])) {
                $message = is_array($decoded['error'])
                    ? (string) ($decoded['error']['message'] ?? 'Signal request failed')
                    : (string) $decoded['error'];
                throw new RuntimeException($message);
            }

            $result = $decoded['result'] ?? [];

            return is_array($result) ? $result : ['result' => $result];
        }

        fclose($fp);
        throw new RuntimeException('Signal room did not answer.');
    }

    public function send(string $message, ?string $senderName = null): void
    {
        $groupId = (string) config('signal.group_id');
        $groupName = (string) config('signal.group_name');
        if (! $this->allows($groupId, $groupName)) {
            throw new RuntimeException('Refusing to send. The configured room is not RichBot9000Admin.');
        }

        $name = trim($senderName ?: (string) config('signal.sender_name'));
        $body = trim($message);
        if ($body === '') {
            throw new RuntimeException('Message is empty.');
        }
        if ($name !== '' && ! str_starts_with($body, $name.':')) {
            $body = $name.': '.$body;
        }

        $this->sendTo($groupId, $groupName, $body, $name);
    }

    public function sendTo(string $groupId, string $groupName, string $message, ?string $senderName = null): void
    {
        if (! $this->allows($groupId, $groupName)) {
            throw new RuntimeException('Refusing to send. That Signal room is not allowed.');
        }

        $name = trim($senderName ?: (string) config('signal.sender_name'));
        $body = trim($message);
        if ($body === '') {
            throw new RuntimeException('Message is empty.');
        }
        if ($name !== '' && ! str_starts_with($body, $name.':')) {
            $body = $name.': '.$body;
        }

        $this->rpc('send', [
            'groupId' => $groupId,
            'message' => $body,
            'notifySelf' => true,
        ]);
        SignalRelay::rememberOutbound($body);
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    public function remember(array $notification): ?array
    {
        $envelope = $notification['params']['envelope']
            ?? $notification['envelope']
            ?? null;
        if (! is_array($envelope) && (isset($notification['dataMessage']) || isset($notification['syncMessage']))) {
            $envelope = $notification;
        }
        if (! is_array($envelope) && is_array($notification['params'] ?? null) && (isset($notification['params']['dataMessage']) || isset($notification['params']['syncMessage']))) {
            $envelope = $notification['params'];
        }
        if (! is_array($envelope)) {
            return null;
        }

        $data = $envelope['dataMessage'] ?? $envelope['syncMessage']['sentMessage'] ?? null;
        if (! is_array($data)) {
            return null;
        }

        $group = $data['groupInfo'] ?? $data['group'] ?? [];
        if (! is_array($group)) {
            $group = [];
        }
        $groupId = (string) ($group['groupId'] ?? $group['id'] ?? '');
        $groupName = (string) ($group['groupName'] ?? $group['name'] ?? '');
        if (! $this->allows($groupId, $groupName)) {
            return null;
        }

        $text = trim((string) ($data['message'] ?? ''));
        if ($text === '') {
            return null;
        }

        $row = [
            'at' => now()->toIso8601String(),
            'timestamp' => $data['timestamp'] ?? $envelope['timestamp'] ?? null,
            'source' => $envelope['sourceName'] ?? $envelope['sourceNumber'] ?? $envelope['source'] ?? null,
            'message' => $text,
        ];

        $path = $this->inboxPath();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0750, true);
        }
        file_put_contents($path, json_encode($row, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);

        $server = \App\Models\SignalServer::query()
            ->where('status', 'active')
            ->where('group_id', $groupId)
            ->first();
        if ($server) {
            app(SignalInbound::class)->deliver($server, $row);
        }
        app(SignalRelay::class)->appendInbound($row);

        return $row;
    }
}
