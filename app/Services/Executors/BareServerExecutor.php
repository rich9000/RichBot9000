<?php

namespace App\Services\Executors;

use App\Http\Controllers\BareWebsocketServerController;
use Exception;

class BareServerExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function bare_server_status($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'A signed-in user is required'];
        }
        try {
            $status = app(BareWebsocketServerController::class)->status()->getData(true);

            return ['success' => true, 'data' => $this->present($status)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function bare_server_start($arguments)
    {
        return $this->run('start');
    }

    public function bare_server_stop($arguments)
    {
        return $this->run('stop');
    }

    public function bare_server_restart($arguments)
    {
        return $this->run('restart');
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'bare_server_status',
                'description' => 'Show whether bare:server is running, pid, relays, and keep-alive',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'bare_server_start',
                'description' => 'Start bare:server. Only call this when they clearly ask to start it.',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'bare_server_stop',
                'description' => 'Stop bare:server. Only call this when they clearly ask to stop it. This drops live voice graphs.',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'bare_server_restart',
                'description' => 'Restart bare:server. Only call this when they clearly ask to restart it. This drops live voice graphs.',
                'strict' => true,
                'parameters' => [],
            ],
        ];
    }

    private function run(string $action): array
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        try {
            $controller = app(BareWebsocketServerController::class);
            $response = $controller->{$action}();
            $status = $response->getData(true);

            return [
                'success' => (bool) ($status['success'] ?? $response->isSuccessful()),
                'data' => $this->present($status),
                'message' => $status['message'] ?? null,
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function admin(): bool
    {
        return $this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin();
    }

    private function present(array $status): array
    {
        $server = $status['server'] ?? [];
        $supervisor = $status['supervisor'] ?? [];

        return [
            'running' => (bool) ($server['running'] ?? false),
            'pid' => $server['pid'] ?? null,
            'uptime' => $server['uptime'] ?? null,
            'command' => $server['command'] ?? 'bare:server',
            'keep_alive' => (bool) ($supervisor['keep_alive'] ?? false),
            'supervisor' => $supervisor['active'] ?? null,
            'relay_count' => count($status['relays'] ?? []),
            'url' => $status['config']['url'] ?? null,
            'message' => $status['message'] ?? null,
            'serverv2_running' => (bool) ($status['serverv2']['running'] ?? false),
        ];
    }
}
