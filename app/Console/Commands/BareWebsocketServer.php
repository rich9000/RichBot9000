<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenSwoole\WebSocket\Server;
use OpenSwoole\WebSocket\Frame;
use OpenSwoole\Table;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Models\Assistant;
use Symfony\Component\Process\Process;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use App\Models\Conversation;
use App\Models\RemoteRichbot;
use App\Services\RemoteRichbotAccess;
use App\Services\RemoteRichbotKeywordService;
use App\Services\TeleprompterRoomService;

class BareWebsocketServer extends Command
{
    protected $signature = 'bare:server {--port=9502 : Port to listen on (use another port for a side test server)}';
    protected $description = 'Start WebSocket server for handling Twilio calls and OpenAI integration';

    private Table $clientTable;
    private Table $roomTable;
    private array $openAiConnections = [];
    private array $pendingTwilioAudio = [];
    private array $lastVisionAt = [];

    private bool $debug = false;

    public function __construct()
    {
        parent::__construct();
        
        // Initialize client table
        $this->clientTable = new Table(1024);
        $this->clientTable->column('device_id', Table::TYPE_STRING, 64);
        $this->clientTable->column('type', Table::TYPE_STRING, 32);
        $this->clientTable->column('monitor_fd', Table::TYPE_INT);
        $this->clientTable->column('room_id', Table::TYPE_STRING, 64);
        $this->clientTable->column('conversation_id', Table::TYPE_STRING, 64);
        $this->clientTable->column('user_id', Table::TYPE_INT);
        $this->clientTable->column('assistant_id', Table::TYPE_STRING, 64);
        $this->clientTable->column('monitor_assistant_id', Table::TYPE_INT);
        $this->clientTable->column('last_seen', Table::TYPE_INT);
        $this->clientTable->column('services', Table::TYPE_STRING, 1024);
        $this->clientTable->column('status', Table::TYPE_STRING, 32);
        $this->clientTable->column('stream_sid', Table::TYPE_STRING, 64);
        $this->clientTable->column('api_token', Table::TYPE_STRING, 64);
        $this->clientTable->create();

        // Initialize room table
        $this->roomTable = new Table(1024);
        $this->roomTable->column('name', Table::TYPE_STRING, 64);
        $this->roomTable->column('created_at', Table::TYPE_INT);
        $this->roomTable->column('last_activity', Table::TYPE_INT);
        $this->roomTable->column('clients', Table::TYPE_STRING, 1024);
        $this->roomTable->create();
    }

    public function handle()
    {
        $this->info("Starting Bare WebSocket Server...");
        $server = new Server('0.0.0.0', (int) $this->option('port'), SWOOLE_PROCESS, SWOOLE_SOCK_TCP | SWOOLE_SSL);

        $this->configureSSL($server);
        $this->configureServer($server);

        // Log tables every 20 seconds
        \OpenSwoole\Timer::tick(20000, function() {
            $this->logTableContents();
        });

        // Clean up empty rooms every 30 seconds
        \OpenSwoole\Timer::tick(30000, function() {
            $this->cleanupEmptyRooms();
        });

        $server->start();
    }

    private function configureSSL(Server $server)
    {
        $this->info("Configuring SSL...");
        $server->set([
            'ssl_cert_file' => config('app.ssl_cert_file'),
            'ssl_key_file' => config('app.ssl_key_file'),
            'ssl_verify_peer' => false,
        ]);
    }

    private function configureServer(Server $server)
    {
        $server->on('start', function() {
            $this->info("[SERVER] Bare WebSocket server started on:");
            $this->info("  - Local: wss://richbot9000.local:9502");
            $this->info("  - Public: wss://".config('app.domain').":".config('app.ws_port_alt'));
        });

        // Push queued device commands right away instead of waiting for the kiosk's 10s poll.
        $server->on('workerStart', function ($server, $workerId) {
            if ((int) $workerId === 0) {
                \OpenSwoole\Timer::tick(1000, function () use ($server) {
                    $this->pushQueuedDeviceCommands($server);
                });
            }
        });

        $server->on('open', function($server, $request) {
            $this->handleOpen($server, $request);
        });

        $server->on('message', function($server, $frame) {
            $this->handleMessage($server, $frame);
        });

        $server->on('close', function($server, $fd) {
            $this->handleClose($server, $fd);
        });
    }

    private function handleOpen(Server $server, $request)
    {
        $path = parse_url($request->server['request_uri'] ?? '', PHP_URL_PATH) ?: ($request->server['request_uri'] ?? '');
        $fd = $request->fd;
        $apiToken = $request->get['token'] ?? null;
        $ticket = $request->get['ticket'] ?? null;
        $deviceSecret = $request->get['device_secret'] ?? null;
        $this->info("[SERVER] New connection from fd: {$fd}, path: {$path}");

        // Parse path to determine connection type
        $parts = explode('/', trim($path, '/'));
        
        if (count($parts) >= 1) {
            $type = $parts[0];
            
            
            
            switch ($type) {
                case 'twilio':
                case 'twilio-outbound':
                    $room = $parts[1] ?? null;
                    $callSid = $parts[2] ?? null;
                    $this->handleTwilioConnection($server, $fd, $room, $callSid);
                    break;
                case 'twilio-inbound':
                    Log::info("[SERVER] Twilio inbound connection **************************", [
                        'room' => $parts[1] ?? null,
                        'callSid' => $parts[2] ?? null,
                        'fd' => $fd,
                        'path' => $path
                    ]);

                    $room = $parts[1] ?? null;
                    $callSid = $parts[2] ?? null;
                    $this->handleTwilioConnection($server, $fd, $room, $callSid);
                    break;
                case 'openai':
                case 'openai-realtime':
                    $room = $parts[1] ?? null;
                    $this->handleOpenAIRealtimeConnection($server, $fd, $room);
                    break;
                case 'monitor':
                    $room = $parts[1] ?? null;
                    $this->handleMonitorConnection($server, $fd, $room);
                    break;
                case 'webclient':
                    $assistantId = $parts[1] ?? null;
                    $this->handleWebClientConnection($server, $fd, $assistantId, $apiToken, $ticket);
                    break;
                case 'remote-richbot':
                    $deviceId = $parts[1] ?? null;
                    $this->handleRemoteRichbotConnection($server, $fd, $deviceId, $apiToken, $deviceSecret);
                    break;
                case 'dashboard':
                    $room = $parts[1] ?? null;
                    $this->handleDashboardConnection($server, $fd, $room, false, $apiToken);
                    break;
                case 'remote-richbot-manager':
                    $room = $parts[1] ?? null;
                    $this->handleDashboardConnection($server, $fd, $room, true, $apiToken);
                    break;
                case 'teleprompter':
                    $this->handleTeleprompterConnection($server, $fd, $ticket);
                    break;
                default:
                    $this->error("[SERVER] Unknown connection type: {$type}");
                    $server->close($fd);
                    break;
            }
        } else {
            $this->error("[SERVER] Invalid path format");
            $server->close($fd);
        }
    }

    private function handleWebClientConnection(Server $server, $fd, $assistantId = null, $apiToken = null, $ticket = null)
    {
        $this->info("[SERVER] New webclient connection for assistant: {$assistantId}");

        $room = null;
        $user = null;
        $conversationId = null;

        if ($ticket) {
            $payload = Cache::pull('voice_ticket:'.$ticket);
            if (!is_array($payload) || empty($payload['user_id'])) {
                Log::warning('Voice ticket invalid or expired', ['fd' => $fd]);
                $server->disconnect($fd, 1008, 'Authentication failed');
                return;
            }
            if (!empty($payload['assistant_id']) && $assistantId && (string) $payload['assistant_id'] !== (string) $assistantId) {
                Log::warning('Voice ticket assistant mismatch', [
                    'fd' => $fd,
                    'ticket_assistant' => $payload['assistant_id'],
                    'path_assistant' => $assistantId,
                ]);
                $server->disconnect($fd, 1008, 'Authentication failed');
                return;
            }
            $user = User::find($payload['user_id']);
            $conversationId = $payload['conversation_id'] ?? null;
            $assistantId = $payload['assistant_id'] ?? $assistantId;
            $room = $payload['room'] ?? null;
            if (!$user) {
                $server->disconnect($fd, 1008, 'Authentication failed');
                return;
            }
        } elseif ($apiToken) {
            $accessToken = PersonalAccessToken::findToken($apiToken);

            if (!$accessToken) {
                Log::warning('Token not found in database');
                $server->disconnect($fd, 1008, 'Authentication failed');
                return;
            }

            $user = $accessToken->tokenable;

            if (!$user) {
                Log::warning('Authentication failed', [
                    'fd' => $fd,
                    'token_present' => true,
                ]);
                $server->disconnect($fd, 1008, 'Authentication failed');
                return;
            }
            Log::info('User authenticated successfully', [
                'user_id' => $user->id,
                'user_name' => $user->name
            ]);
        }

        $clientInfo = [
            'device_id' => 'webclient_' . $fd,
            'type' => 'webclient',
            'assistant_id' => $assistantId !== null && $assistantId !== '' ? (string) $assistantId : '',
            'room_id' => $room ? (string) $room : '',
            'api_token' => $ticket ? '' : (string) ($apiToken ?? ''),
            'user_id' => $user ? (int) $user->id : 0,
            'conversation_id' => $conversationId ? (string) $conversationId : '',
            'last_seen' => time(),
            'services' => json_encode(['audio']),
        ];

        $this->storeClient($fd, $clientInfo);

        if ($room) {
            $this->joinRoom($server, $fd, $room);
            $this->info("[SERVER] Webclient joined room: {$room}");
            return;
        }

        if ($assistantId) {
            $this->startAssistantChat($server, $fd, $assistantId, $user, false, $conversationId);
            $this->info("[SERVER] Started assistant: {$assistantId}");
        }
    }

    private function handleRemoteRichbotConnection(Server $server, $fd, $deviceId = null, $apiToken = null, $deviceSecret = null)
    {
        $deviceId = $this->tableString($deviceId);
        if ($deviceId === '') {
            $this->error('[SERVER] Remote richbot missing device id');
            $server->close($fd);
            return;
        }

        // Headless devices log in with their own secret. Until claimed they have no owner
        // and can only wait for their pairing code to be entered.
        if (! $apiToken && $deviceSecret) {
            $access = app(RemoteRichbotAccess::class);
            $device = $access->deviceFromSecret($deviceId, $deviceSecret);
            if (! $device) {
                Log::warning('[SERVER] Headless device refused', ['fd' => $fd]);
                $server->disconnect($fd, 1008, 'Unknown device');
                return;
            }
            $this->connectRemoteRichbot($server, $fd, $deviceId, '', (int) $device->user_id);
            $server->push($fd, json_encode(['type' => 'device_config'] + $access->deviceConfig($device)));
            return;
        }

        $user = null;
        if (! $apiToken) {
            Log::warning('[SERVER] Remote richbot missing token', ['fd' => $fd]);
            $server->disconnect($fd, 1008, 'Authentication failed');
            return;
        }
        $accessToken = PersonalAccessToken::findToken($apiToken);
        $user = $accessToken?->tokenable;
        if (! $user) {
            Log::warning('[SERVER] Remote richbot auth failed', ['fd' => $fd]);
            $server->disconnect($fd, 1008, 'Authentication failed');
            return;
        }
        // The device must be registered (POST /api/remote-richbots/register) and owned by
        // this user, unowned (claimed now), or this user must be a device admin.
        $access = app(RemoteRichbotAccess::class);
        $device = $access->findByDeviceId($deviceId);
        if (! $device || ! $access->canClaim($user, $device)) {
            Log::warning('[SERVER] Remote richbot device refused', ['fd' => $fd, 'user_id' => $user->id, 'registered' => (bool) $device]);
            $server->disconnect($fd, 1008, 'Device not allowed');
            return;
        }

        $this->connectRemoteRichbot($server, $fd, $deviceId, (string) $apiToken, (int) $user->id);
    }

    private function connectRemoteRichbot(Server $server, $fd, string $deviceId, string $apiToken, int $userId): void
    {
        $room = 'remote-'.$deviceId;
        $clientInfo = [
            'device_id' => substr($deviceId, 0, 64),
            'type' => 'remote_richbot',
            'assistant_id' => '',
            'room_id' => $room,
            'api_token' => $apiToken,
            'user_id' => $userId,
            'conversation_id' => '',
            'last_seen' => time(),
            'services' => json_encode(['audio' => true, 'video' => true, 'screen' => true, 'text' => true, 'speaker' => true]),
            'status' => 'connected',
        ];
        $this->storeClient($fd, $clientInfo);
        $this->joinRoom($server, $fd, $room);
        $this->touchRemoteRichbot($deviceId, 'online', $userId ?: null);

        $server->push($fd, json_encode([
            'type' => 'welcome',
            'device_id' => $deviceId,
            'room' => $room,
        ]));

        $this->info("[SERVER] Remote richbot connected: {$deviceId}");
    }

    private function touchRemoteRichbot(string $deviceId, string $status, $userId = null): void
    {
        try {
            $row = RemoteRichbot::where('remote_richbot_id', $deviceId)->first();
            if (! $row) {
                return;
            }
            $row->status = $status;
            $row->last_seen = now();
            if ($userId && ! $row->user_id) {
                $row->user_id = $userId;
            }
            $row->save();
        } catch (\Throwable $e) {
            Log::warning('[SERVER] Failed to touch remote richbot', [
                'device_id' => $deviceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function addAssistantToRoom(Server $server, $fd, $assistantId, $room,$user = null,$audioOutput = null)
    {
        if (! app(RemoteRichbotAccess::class)->mayStartAssistant($user, $assistantId)) {
            Log::warning('[SERVER] Assistant start refused', ['fd' => $fd, 'assistant_id' => $assistantId, 'user_id' => $user?->id]);
            $server->push($fd, json_encode(['type' => 'error', 'message' => 'You are not allowed to use this assistant.']));
            return;
        }
        $this->info("[SERVER] Adding assistant: {$assistantId} to room: {$room}");


        $command = [];
        $command[] = '/usr/bin/screen';
        $command[] = '-dmS';  // Detached mode with session name
        $command[] = 'richbot_assistants';  // Single screen session for all assistants
        $command[] = (string) config('app.php_binary', '/usr/bin/php');
        $command[] = ''.config('app.base_path').'/artisan';
        $command[] = 'bare:assistant-v2';
        $command[] = $room;
        $command[] = $assistantId;
        if($user)
        {
            $command[] = '--user_id='.$user->id;
        }
        if($audioOutput == 'pcm16')
        {
            $command[] = '--audio-output-pcm16';
        }
        
        Log::info("Command: ".implode(' ', $command));
        
        $username = 'unknown';
        Log::info("[SERVER] Starting assistant chat: {$assistantId} in room: {$room} for user: {$username}");
        
        $process = new Process($command);
        $process->start();

        
        
    }




    private function startAssistantChat(Server $server, $fd, $assistantId, $user = null, $voice_enabled = false, $conversationId = null)
    {
        if (! app(RemoteRichbotAccess::class)->mayStartAssistant($user, $assistantId)) {
            Log::warning('[SERVER] Assistant chat refused', ['fd' => $fd, 'assistant_id' => $assistantId, 'user_id' => $user?->id]);
            $server->push($fd, json_encode(['type' => 'error', 'message' => 'You are not allowed to use this assistant.']));
            return;
        }

        $room = 'webclient_'.$fd.'_assistant_'.$assistantId;

        $this->joinRoom($server, $fd, $room);

        $clientInfo = $this->clientTable->get($fd);
        if ($clientInfo && $conversationId) {
            $clientInfo['conversation_id'] = (string) $conversationId;
            $this->storeClient($fd, $clientInfo);
        }

        $command = [(string) config('app.php_binary', '/usr/bin/php'), ''.config('app.base_path').'/artisan', 'bare:assistant-v2', $room, $assistantId, '--audio-output-pcm16'];
        if($user)
        {
            $command[] = '--user_id='.$user->id;
        }
        if ($conversationId) {
            $command[] = '--conversation_id='.$conversationId;
        }

        $username = $user ? $user->name : 'unknown';
        $this->info("[SERVER] Starting assistant chat: {$assistantId} in room: {$room} for user: {$username}");

        $process = new Process($command);
        $process->start();
    }   

    private function joinRoom(Server $server, int $fd, string $room)
    {
        $clientInfo = $this->clientTable->get($fd);
        $clientInfo['room_id'] = $room;
        $this->storeClient($fd, $clientInfo);

        $this->info("[SERVER] Joining room: {$room}");

        $roomTable = $this->roomTable->get($room);
        $clients = [];

        //if room does not exist, create it
        if(!$roomTable)
        {
            $this->info("[SERVER] Room does not exist, creating it");

            $clients[$fd] = $fd;
            $this->roomTable->set($room, [
                'name' => $room,
                'created_at' => time(),
                'last_activity' => time(),
                'clients' => json_encode($clients)
            ]);

            $this->info("[SERVER] Room created: {$room}");
        } else {
            $this->info("[SERVER] Room exists, adding client to it");

            $clients = json_decode($roomTable['clients'], true);
            $clients[$fd] = $fd;
            $this->roomTable->set($room, [
                'name' => $room,
                'created_at' => $roomTable['created_at'],
                'last_activity' => time(),
                'clients' => json_encode($clients)
            ]);
        }

        // Log table contents
        $this->logTableContents();

        // Send joined message to the joining client
        $server->push($fd, json_encode([
            'type' => 'joined',
            'room' => $room,
            'members' => array_map(function($clientFd) {
                $info = $this->clientTable->get($clientFd);
                return [
                    'fd' => $clientFd,
                    'type' => $this->tableString($info['type'] ?? ''),
                    'device_id' => $this->tableString($info['device_id'] ?? ''),
                ];
            }, array_keys($clients))
        ]));

        // Notify other clients in the room
        foreach($clients as $clientFd) {
            if($clientFd != $fd) {
                $server->push($clientFd, json_encode([
                    'type' => 'user_joined',
                    'room' => $room,
                    'user' => $fd,
                    'member_type' => $this->tableString($clientInfo['type'] ?? ''),
                    'member_name' => $this->tableString($clientInfo['device_id'] ?? ''),
                ]));
            }
        }
    }

    private function logTableContents()
    {
        $timestamp = date('Y-m-d H:i:s');
        $output = "\n[SERVER] Table Contents at {$timestamp}\n";
        $output .= "==========================================\n\n";

        // Clients Section
        $output .= "Connected Clients:\n";
        $output .= "-----------------\n";
        foreach ($this->clientTable as $fd => $info) {
            $output .= sprintf(
                "Client FD: %d\n" .
                "  Device ID: %s\n" .
                "  Type: %s\n" .
                "  Room ID: %s\n" .
                "  User ID: %s\n" .
                "  Assistant ID: %s\n" .
                "  Last Seen: %s\n" .
                "  Services: %s\n" .
                "  Status: %s\n" .
                "  Stream SID: %s\n" .
                "  API Token: %s\n\n",
                $fd,
                $info['device_id'],
                $info['type'],
                $info['room_id'] ?? 'None',
                $info['user_id'] ?? 'None',
                $info['assistant_id'] ?? 'None',
                date('Y-m-d H:i:s', $info['last_seen']),
                implode(', ', json_decode($info['services'], true)),
                $info['status'],
                $info['stream_sid'] ?? 'None',
                $info['api_token'] ?? 'None'
            );
        }

        // Rooms Section
        $output .= "Active Rooms:\n";
        $output .= "------------\n";
        foreach ($this->roomTable as $roomId => $info) {
            $clients = json_decode($info['clients'], true);
            $output .= sprintf(
                "Room ID: %s\n" .
                "  Name: %s\n" .
                "  Created: %s\n" .
                "  Last Activity: %s\n" .
                "  Connected Clients: %s\n\n",
                $roomId,
                $info['name'],
                date('Y-m-d H:i:s', $info['created_at']),
                date('Y-m-d H:i:s', $info['last_activity']),
                implode(', ', array_keys($clients))
            );
        }

        $output .= "==========================================\n";
        
        // Log the formatted output
        Log::info($output);
    }

    private function tableString($value): string
    {
        return rtrim((string) $value, "\0");
    }

    /**
     * OpenSwoole Table rejects int/null in TYPE_STRING columns (and vice versa).
     * Ticket payloads send assistant_id as an int and that used to kill the worker
     * before the Realtime relay started — Call looked connected but had no audio.
     */
    private function storeClient($fd, array $info): bool
    {
        $stringCols = [
            'device_id' => 64,
            'type' => 32,
            'room_id' => 64,
            'conversation_id' => 64,
            'assistant_id' => 64,
            'services' => 1024,
            'status' => 32,
            'stream_sid' => 64,
            'api_token' => 64,
        ];
        $intCols = ['monitor_fd', 'user_id', 'monitor_assistant_id', 'last_seen'];

        foreach ($stringCols as $col => $len) {
            if (array_key_exists($col, $info)) {
                $info[$col] = substr($this->tableString($info[$col] ?? ''), 0, $len);
            }
        }
        foreach ($intCols as $col) {
            if (array_key_exists($col, $info)) {
                $info[$col] = (int) ($info[$col] ?? 0);
            }
        }

        return $this->clientTable->set($fd, $info);
    }

    private function isTwilioStreamSid(?string $sid): bool
    {
        $sid = $this->tableString($sid);
        return (bool) preg_match('/^MZ[a-zA-Z0-9]{32}$/', $sid);
    }

    private function sendAudioToTwilio(Server $server, $twilioFd, string $payload, ?string $streamSid): void
    {
        $streamSid = $this->tableString($streamSid);
        if ($this->isTwilioStreamSid($streamSid)) {
            $server->push($twilioFd, json_encode([
                'event' => 'media',
                'streamSid' => $streamSid,
                'media' => ['payload' => $payload],
            ]));
            return;
        }

        $this->pendingTwilioAudio[$twilioFd] = $this->pendingTwilioAudio[$twilioFd] ?? [];
        if (count($this->pendingTwilioAudio[$twilioFd]) >= 250) {
            array_shift($this->pendingTwilioAudio[$twilioFd]);
        }
        $this->pendingTwilioAudio[$twilioFd][] = $payload;
    }

    private function flushPendingTwilioAudio(Server $server, $fd, string $streamSid): void
    {
        $chunks = $this->pendingTwilioAudio[$fd] ?? [];
        unset($this->pendingTwilioAudio[$fd]);
        foreach ($chunks as $payload) {
            $this->sendAudioToTwilio($server, $fd, $payload, $streamSid);
        }
    }

    private function notifyRoomTwilioStreamStarted(Server $server, string $room, string $streamSid, ?string $callSid = null): void
    {
        $notice = json_encode([
            'type' => 'twilio_stream_started',
            'streamSid' => $streamSid,
            'callSid' => $callSid,
            'room' => $room,
        ]);

        foreach ($this->clientTable as $clientFd => $info) {
            if ($this->tableString($info['room_id'] ?? '') === $room && $this->tableString($info['type'] ?? '') === 'openai') {
                $server->push($clientFd, $notice);
            }
        }
    }

    private function roomHasType(string $room, string $type): bool
    {
        $room = $this->tableString($room);
        $type = $this->tableString($type);
        foreach ($this->clientTable as $info) {
            if ($this->tableString($info['room_id'] ?? '') === $room
                && $this->tableString($info['type'] ?? '') === $type
            ) {
                return true;
            }
        }
        return false;
    }

    private function pushToRoomClients(Server $server, string $room, array $payload, array $types): void
    {
        $room = $this->tableString($room);
        $wanted = array_map(fn ($type) => $this->tableString($type), $types);
        foreach ($this->clientTable as $clientFd => $info) {
            if ($this->tableString($info['room_id'] ?? '') !== $room) {
                continue;
            }
            if (in_array($this->tableString($info['type'] ?? ''), $wanted, true)) {
                $server->push($clientFd, json_encode($payload));
            }
        }
    }

    private function endRoomCall(Server $server, string $room, string $reason, ?int $exceptFd = null): void
    {
        $room = $this->tableString($room);
        if ($room === '') {
            return;
        }

        Log::info('[SERVER] Ending room call', [
            'room' => $room,
            'reason' => $reason,
        ]);

        $notice = [
            'type' => 'call_ended',
            'reason' => $reason,
            'room' => $room,
        ];
        $this->pushToRoomClients($server, $room, $notice, ['webclient', 'monitor', 'dashboard']);

        $toClose = [];
        foreach ($this->clientTable as $clientFd => $info) {
            if ($exceptFd !== null && (int) $clientFd === (int) $exceptFd) {
                continue;
            }
            if ($this->tableString($info['room_id'] ?? '') !== $room) {
                continue;
            }
            $type = $this->tableString($info['type'] ?? '');
            if (in_array($type, ['openai', 'webclient', 'monitor'], true)) {
                $toClose[] = $clientFd;
            }
        }
        foreach ($toClose as $clientFd) {
            $server->close($clientFd);
        }
    }

    private function handleTwilioStart(Server $server, int $fd, array $data): void
    {
        $streamSid = $data['streamSid'] ?? ($data['start']['streamSid'] ?? '');
        $callSid = $data['start']['callSid'] ?? null;
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            return;
        }

        $clientInfo['stream_sid'] = $this->tableString($streamSid);
        $this->storeClient($fd, $clientInfo);
        $this->flushPendingTwilioAudio($server, $fd, $clientInfo['stream_sid']);

        $room = $this->tableString($clientInfo['room_id'] ?? '');
        $this->notifyRoomTwilioStreamStarted($server, $room, $clientInfo['stream_sid'], $callSid);

        Log::info('[SERVER] Twilio stream started', [
            'stream_sid' => $clientInfo['stream_sid'],
            'call_sid' => $callSid,
            'room' => $room,
            'fd' => $fd,
        ]);
    }

    private function handleTwilioConnection(Server $server, int $fd, string $room, string $callSid)
    {
        $this->info("[SERVER] New connection in room: {$room}");
        
        // Store client information. stream_sid must be the Media Stream SID (MZ...),
        // which arrives on the Twilio "start" event — not the Call SID (CA...).
        $clientInfo = [ 
            'device_id' => 'twilio_inbound_' . $fd,
            'type' => 'twilio_inbound',
            'room_id' => $room,
            'last_seen' => time(),
            'services' => json_encode(['audio']),
            'status' => 'connected',
            'stream_sid' => '',
        ];

        $conversation = Conversation::where('id', $room)->first();
        if($conversation){
            $clientInfo['conversation_id'] = $conversation->id;

            Log::info("[SERVER] Conversation found", [
                
                'path_state' => $conversation->path_state
            ]);

            if(isset($conversation->path_state['monitor_call'])){
                

                Log::info("[SERVER] Monitor call found #########################", [
                    'monitor_call' => $conversation->path_state['monitor_call']
                ]);

                $path_state = $conversation->path_state ?? [];
                $path_state['richbot_user']['fd'] = $fd;
                $path_state['monitor_call']['target_fd'] = $fd;
                $conversation->path_state = $path_state;
                $conversation->save();

                $monitor_call = $conversation->path_state['monitor_call'];
                           
                $clientInfo['monitor_assistant_id'] = $monitor_call['assistantId'];

                $command = [];
                $command[] = '/usr/bin/screen';
                $command[] = '-dmS';  // Detached mode with session name
                $command[] = 'richbot_assistants';  // Same screen session as assistants
                $command[] = (string) config('app.php_binary', '/usr/bin/php');
                $command[] = ''.config('app.base_path').'/artisan';
                $command[] = 'bare:monitor';
                $command[] = $conversation->id;

                Log::info("Monitor command: ".implode(' ', $command));
                
                $process = new Process($command);
                $process->start();

                Log::info("ConversationPathService: monitor process started", [
                    'conversation_id' => $conversation->id,
                    'command' => implode(' ', $command)
                ]);



               
            }
        }
        
        $this->storeClient($fd, $clientInfo);
        $this->joinRoom($server, $fd, $room);

        $this->info("[SERVER] Twilio inbound client joined room: {$room} with callSid: {$callSid}");
        $this->logTableContents();
    }
    

    private function handleTwilioOutboundConnection(Server $server, int $fd, string $room, string $callSid)
    {
        $this->info("[SERVER] New outbound connection in room: {$room}");
        
        // Store client information
        $clientInfo = [
            'device_id' => 'twilio_' . $fd,
            'type' => 'twilio_inbound',
            'room_id' => $room,
            'last_seen' => time(),
            'services' => json_encode(['audio']),
            'status' => 'connected',
            'stream_sid' => '',
        ];
        
        $this->storeClient($fd, $clientInfo);
        $this->joinRoom($server, $fd, $room);
    }

    private function handleOpenAIRealtimeConnection(Server $server, int $fd, string $room)
    {
        $this->info("[SERVER] New realtime connection in room: {$room}");
        
        // Store client information
        $clientInfo = [
            'device_id' => 'openai_' . $fd,
            'type' => 'openai',
            'room_id' => $room,
            'last_seen' => time(),
            'services' => json_encode(['audio', 'text']),
            'status' => 'connected'
        ];
        
        $this->storeClient($fd, $clientInfo);

        // Join the room if provided
        if ($room) {
            $this->joinRoom($server, $fd, $room);
            $this->info("[SERVER] OpenAI client joined room: {$room}");
            foreach ($this->clientTable as $clientFd => $info) {
                if ($this->tableString($info['type'] ?? '') === 'twilio_inbound'
                    && $this->tableString($info['room_id'] ?? '') === $room
                    && $this->isTwilioStreamSid($info['stream_sid'] ?? '')
                ) {
                    $server->push($fd, json_encode([
                        'type' => 'twilio_stream_started',
                        'streamSid' => $this->tableString($info['stream_sid']),
                        'room' => $room,
                    ]));
                    break;
                }
            }
            $this->logTableContents();
        }
    }

    private function handleMonitorConnection(Server $server, int $fd, string $room)
    {
        $this->info("[SERVER] New monitor connection");
        
        // Store client information
        $clientInfo = [
            'device_id' => 'monitor_' . $fd,
            'type' => 'monitor',
            'room_id' => null, // Monitor doesn't join a room
            'last_seen' => time(),
            'services' => json_encode(['audio', 'text']),
            'status' => 'connected',
            'monitor_fd' => null // Monitor doesn't monitor itself
        ];
        
        $this->storeClient($fd, $clientInfo);

        $conversation = Conversation::where('id', $room)->first();
        if($conversation){
            $clientInfo['conversation_id'] = $conversation->id;


            if($conversation->path_state['monitor_call']){                
                
                $monitor_call = $conversation->path_state['monitor_call'];

                $clientInfo['monitor_assistant_id'] = (string)$monitor_call['assistantId'];
                $target_fd = $monitor_call['target_fd'];
                $target_info = $this->clientTable->get($target_fd);
                if($target_info){
                    $target_info['monitor_fd'] = $fd;
                    $this->storeClient($target_fd, $target_info);
                }


                $this->info("[SERVER] Monitor client {$fd} connected to monitor target {$target_fd}");

                if($monitor_call['startInteractive']){
                    $command = [];
                    $command[] = '/usr/bin/screen';
                    $command[] = '-dmS';  // Detached mode with session name
                    $command[] = 'richbot_assistants';  // Same screen session as others
                    $command[] = (string) config('app.php_binary', '/usr/bin/php');
                    $command[] = ''.config('app.base_path').'/artisan';
                    $command[] = 'bare:assistant';
                    $command[] = $target_info['room_id'];
                    $command[] = $monitor_call['assistantId'];

                    Log::info("Monitor assistant command: ".implode(' ', $command));
                    
                    $process = new Process($command);
                    $process->start();

                    Log::info("ConversationPathService: monitor assistant process started", [
                        'room_id' => $target_info['room_id'],
                        'assistant_id' => $monitor_call['assistantId'],
                        'command' => implode(' ', $command)
                    ]);
                }

            }
        }

       
    }

    private function handleDashboardConnection(Server $server, int $fd, ?string $room = null, bool $remoteManager = false, $apiToken = null)
    {
        $this->info("[SERVER] New dashboard connection");
        $roomId = ($remoteManager && $room) ? 'remote-'.$this->tableString($room) : '';

        // Older dashboards put the token in the path (/dashboard/{token}).
        if (! $apiToken && ! $remoteManager && $room) {
            $apiToken = $room;
        }
        $user = $apiToken ? PersonalAccessToken::findToken($apiToken)?->tokenable : null;
        if (! $user) {
            Log::warning('[SERVER] Dashboard auth failed', ['fd' => $fd, 'manager' => $remoteManager]);
            $server->disconnect($fd, 1008, 'Authentication failed');
            return;
        }
        if ($remoteManager && $room) {
            $access = app(RemoteRichbotAccess::class);
            $device = $access->findByDeviceId($this->tableString($room));
            if ($device && ! $access->canUse($user, $device)) {
                Log::warning('[SERVER] Remote manager refused', ['fd' => $fd, 'user_id' => $user->id]);
                $server->disconnect($fd, 1008, 'Device not allowed');
                return;
            }
        }
        $userId = (int) $user->id;

        $clientInfo = [
            'device_id' => $remoteManager && $room
                ? substr('mgr_'.$this->tableString($room), 0, 64)
                : 'dashboard_'.$fd,
            'type' => 'dashboard',
            'room_id' => $roomId ?: null,
            'last_seen' => time(),
            'user_id' => $userId,
            'api_token' => $apiToken ? substr((string) $apiToken, 0, 64) : '',
            'services' => json_encode(['status', 'transcript', 'audio']),
            'status' => 'connected',
        ];

        $this->storeClient($fd, $clientInfo);
        if ($roomId !== '') {
            $this->joinRoom($server, $fd, $roomId);
            $this->info("[SERVER] Remote richbot manager joined room: {$roomId}");
        }
    }

    private function handleMessage(Server $server, Frame $frame)
    {
        try {
            $data = json_decode($frame->data, true);
            $fd = $frame->fd;
            
            // Get client info first
            $clientInfo = $this->clientTable->get($fd);

            // Update last seen if client exists
            if ($clientInfo) {
                $clientInfo['last_seen'] = time();
                $this->storeClient($fd, $clientInfo);

                // Forward message to monitor if one exists
                if (isset($clientInfo['monitor_fd'])) {
                    $monitorFd = $clientInfo['monitor_fd'];
                    $monitorInfo = $this->clientTable->get($monitorFd);
                    
                    if ($monitorInfo && $monitorInfo['type'] === 'monitor') {
                        // Add metadata to the message
                        $monitorMessage = array_merge($data, [
                            'monitored_fd' => $fd,
                            'monitored_type' => $clientInfo['type'],
                            'monitored_device_id' => $clientInfo['device_id']
                        ]);
                        
                        $server->push($monitorFd, json_encode($monitorMessage));
                    }
                }
            } else {
                Log::error("[SERVER] No client info found for fd", ['fd' => $fd]);
                return;
            }

            if($this->debug)
            {
                Log::info("[SERVER] Received message", [
                    'client_type' => $clientInfo['type'] ?? 'unknown',
                    'room' => $clientInfo['room_id'] ?? null,
                    'event' => $data['event'] ?? null,
                    'message_type' => $data['type'] ?? $data['event'] ?? 'unknown',
                    'has_media' => isset($data['media']) || isset($data['data']) || isset($data['delta'])
                ]);
            }

            // Handle clear message
            if (isset($data['event']) && $data['event'] === 'clear') {
                $this->handleClearMessage($server, $fd, $data);
                return;
            }

            if(isset($data['type']) && $data['type'] === 'end_call')
            {
                Log::info("[SERVER] End call received", [
                    'room' => $clientInfo['room_id'] ?? null,
                    'timestamp' => date('Y-m-d H:i:s.u')
                ]);

                $this->handleEndCall($server, $fd);
                return;
            }

            // Skip logging for Twilio inbound media messages
            if (isset($data['client_type']) && $data['client_type'] === 'twilio_inbound' && 
                isset($data['message_type']) && $data['message_type'] === 'media') {
                // Handle the message but don't log it
                $this->handleFromTwilioMediaMessage($server, $fd, $data);
                return;
            }

            // Handle JSON messages
            if (!$data) {
                $this->error("[SERVER] Invalid JSON format");
                return;
            }

            // Log all other incoming messages for debugging
           // Log::info("[SERVER] Received message", [
           //     'client_type' => $clientInfo['type'] ?? 'unknown',
           //     'room' => $clientInfo['room_id'] ?? null,
           //     'message_type' => $data['type'] ?? $data['event'] ?? 'unknown',
           //     'has_media' => isset($data['media']) || isset($data['data']) || isset($data['delta'])
           // ]);


          // Log::info("[SERVER] Received message", [
          //  'client_type' => $clientInfo['type'] ?? 'unknown',
          
        //]);


        if(isset($data['event']) && $data['event'] === 'dtmf')
        {

            $digit = $data['dtmf']['digit'] ?? null;

            Log::info("[SERVER] DTMF received", [
                'room' => $clientInfo['room_id'] ?? null,
                'timestamp' => date('Y-m-d H:i:s.u'),
                'dtmf' => $data['dtmf'] ?? null,
                'digit' => $digit
            ]);
        }

        if (isset($data['event']) && $data['event'] === 'start') {
            $this->handleTwilioStart($server, $fd, $data);
            return;
        }

        if (isset($data['event']) && $data['event'] === 'stop') {
            $room = $this->tableString($clientInfo['room_id'] ?? '');
            Log::info('[SERVER] Twilio stream stopped', [
                'room' => $room,
                'fd' => $fd,
            ]);
            $this->endRoomCall($server, $room, 'Call ended', $fd);
            return;
        }

        if (isset($data['event']) && $data['event'] === 'connected') {
            Log::info('[SERVER] Twilio websocket connected', [
                'room' => $clientInfo['room_id'] ?? null,
                'fd' => $fd,
            ]);
            return;
        }

        if (isset($data['event']) && $data['event'] === 'mark') {
            Log::info("[SERVER] Mark received", [
                'room' => $clientInfo['room_id'] ?? null,
                'timestamp' => date('Y-m-d H:i:s.u'),
                'mark' => $data['mark']['name'] ?? null
            ]);
            Log::info("[BARE SERVER] Mark received, ************** ************** *************forwarding to room members", [
                'mark' => $data['mark']['name'] ?? null,
                'room' => $clientInfo['room_id'],
                'timestamp' => date('Y-m-d H:i:s.u')
            ]);
            
            // Forward mark to all clients in the room
            foreach ($this->clientTable as $clientFd => $info) {
                if ($info['room_id'] === $clientInfo['room_id'] && $clientFd !== $fd) {
                    $server->push($clientFd, json_encode($data));
                }
            }
            return;
        }
            // Handle media messages first
            if (isset($data['event']) && $data['event'] === 'media') {
                if ($clientInfo['type'] === 'twilio_inbound' || $clientInfo['type'] === 'twilio') {
                    if($this->debug)
                    {
                        Log::info("[AUDIO FLOW] Twilio → Server", [
                            'room' => $clientInfo['room_id'] ?? null,
                            'timestamp' => date('Y-m-d H:i:s.u'),
                            'fd' => $fd,
                            'event' => $data['event'],                        
                            'payload_size' => strlen($data['media']['payload'] ?? '')
                        ]);
                    }
                    $this->handleFromTwilioMediaMessage($server, $fd, $data);
                } else if ($clientInfo['type'] === 'openai') {
                    $this->handleFromOpenaiMediaMessage($server, $fd, $data);
                }
                return;
            }

            if($clientInfo['type'] === 'openai')
            {
                $this->handleFromOpenaiMessage($server, $fd, $data);
                return;
            }

            if($clientInfo['type'] === 'webclient')
            {
                $this->handleFromWebClientMessage($server, $fd, $data);
                
            }

            $clientType = $this->tableString($clientInfo['type'] ?? '');
            if ($clientType === 'teleprompter' || $clientType === 'teleprompter_control') {
                $this->handleTeleprompterMessage($server, $fd, $data);
                return;
            }

            $type = $data['type'] ?? null;
            if (!$type && isset($data['event'])) {            
                $type = $data['event'];
                $data['type'] = $type;
            }

            if (!$type) {
                $this->error("[SERVER] Missing message type or event");
                return;
            }

            // Log message for debugging
           // Log::debug("[SERVER] Processing message type: {$type}", [
           //     'room' => $clientInfo['room_id'] ?? null,
           //     'message' => array_keys($data)
          //  ]);

            switch ($type) {
                case 'message':

                    Log::info("[SERVER] Message received from webclient", [
                        'room' => $clientInfo['room_id'] ?? null,
                        'message' => $data
                    ]);

                    foreach ($this->clientTable as $clientFd => $info) {

                        if($clientFd == $fd )
                        {
                            continue;
                        }

                        if($info['type'] == 'openai')
                        {
                            Log::info("[SERVER] Pushing message to openai", [
                                'room' => $clientInfo['room_id'] ?? null,
                                'from_fd' => $fd,
                                'to_fd' => $clientFd,
                                'to_info' => $info,
                                'message' => $data
                            ]);
                            $server->push($clientFd, json_encode($data));
                        }
                        
                    }


                    
                    break;
                case 'media':
                    $this->handleMediaMessage($server, $fd, $data);
                    break;
                case 'media_data':
                    $this->handleMediaDataMessage($server, $fd, $data);
                    break;
                case 'request_server_data':
                case 'get_all_clients':
                    $this->handleRequestServerData($server, $fd);
                    break;
                case 'response.audio.delta':
                case 'response.output_audio.delta':
                    $this->handleAudioDelta($server, $fd, $data);
                    break;
                case 'input_audio_buffer.append':
                    $this->handleInputAudioBufferAppend($server, $fd, $data);
                    break;
                case 'conversation.item.create':
                    $this->handleConversationItemCreate($server, $fd, $data);
                    break;
                case 'response.text.delta':
                    $this->handleTextDelta($server, $fd, $data);
                    break;
                case 'response.text.done':
                    $this->handleTextDone($server, $fd, $data);
                    break;
                case 'response.audio.done':
                    $this->handleAudioDone($server, $fd, $data);
                    break;
                case 'transcript_delta':
                    $this->handleTranscriptDelta($server, $fd, $data);
                    break;
                case 'transcript_complete':
                    $this->handleTranscriptComplete($server, $fd, $data);
                    break;
                case 'start_call':
                    $this->handleStartCall($server, $fd, $data);
                    break;
                case 'end_call':

                    Log::info('[SERVER] End call received', [
                        'room' => $clientInfo['room_id'] ?? null,
                        'timestamp' => date('Y-m-d H:i:s.u')
                    ]);

                    $this->handleEndCall($server, $fd);
                    break;
                case 'mute_call':
                    $this->handleMuteCall($server, $fd, $data);
                    break;
                case 'ping':
                    $this->handlePing($server, $fd);
                    if (($clientInfo['type'] ?? '') === 'remote_richbot') {
                        $this->touchRemoteRichbot($this->tableString($clientInfo['device_id'] ?? ''), 'online');
                    }
                    break;
                case 'device_register':
                    $this->handleDeviceRegister($server, $fd, $data);
                    break;
                case 'device_command':
                    $this->handleDeviceCommand($server, $fd, $data);
                    break;
                case 'device_command_response':
                    $this->handleDeviceCommandResponse($server, $fd, $data);
                    break;
                case 'device_media':
                case 'media':
                case 'media_data':
                    $this->handleDeviceMedia($server, $fd, $data);
                    break;
                case 'attach_assistant':
                    $this->handleAttachAssistant($server, $fd, $data);
                    break;
                case 'device_transcript':
                    $this->handleDeviceTranscript($server, $fd, $data);
                    break;
                case 'response.create':
                    Log::info("[SERVER] Response create", [
                        'room' => $clientInfo['room_id'] ?? null,
                        'timestamp' => date('Y-m-d H:i:s.u')
                    ]);
                    // Forward mark to all clients in the room
                    foreach ($this->clientTable as $clientFd => $info) {
                        if ($info['room_id'] === $clientInfo['room_id'] && $clientFd !== $fd) {
                            $server->push($clientFd, json_encode($data));
                        }
                    }
                    break;
                case 'rate_limits.updated':
                    $this->handleRateLimitsUpdated($server, $fd, $data);
                    break;
                case 'response.output_item.added':
                    $this->handleResponseOutputItemAdded($server, $fd, $data);
                    break;
                case 'conversation.item.created':
                    $this->handleConversationItemCreated($server, $fd, $data);
                    break;
                case 'response.content_part.added':
                    $this->handleResponseContentPartAdded($server, $fd, $data);
                    break;
                case 'response.content_part.done':
                    $this->handleResponseContentPartDone($server, $fd, $data);
                    break;
                case 'response.output_item.done':
                    $this->handleResponseOutputItemDone($server, $fd, $data);
                    break;
                case 'session.created':
                    $this->handleSessionCreated($server, $fd, $data);
                    break;
                case 'session.update':
                    Log::info("[SERVER] Session update", [
                        'room' => $clientInfo['room_id'] ?? null,
                        'timestamp' => date('Y-m-d H:i:s.u')
                    ]);
                    // Forward mark to all clients in the room
                    foreach ($this->clientTable as $clientFd => $info) {
                        if ($info['room_id'] === $clientInfo['room_id'] && $clientFd !== $fd) {
                            $server->push($clientFd, json_encode($data));
                        }
                    }
                    break;
                case 'session.updated':
                    $this->handleSessionUpdated($server, $fd, $data);
                    break;
                case 'dtmf':
                    Log::info("[BARE SERVER] DTMF received, forwarding to room members", [
                        'dtmf' => $data['dtmf'] ?? null,
                        'room' => $clientInfo['room_id'],
                        'timestamp' => date('Y-m-d H:i:s.u')
                    ]);
                    
                    // Forward mark to all clients in the room
                    foreach ($this->clientTable as $clientFd => $info) {
                        if ($info['room_id'] === $clientInfo['room_id'] && $clientFd !== $fd) {
                            $server->push($clientFd, json_encode($data));
                        }
                    }
                    break;
                case 'mark':
                    Log::info("[BARE SERVER] Mark received, forwarding to room members", [
                        'mark' => $data['mark']['name'] ?? null,
                        'room' => $clientInfo['room_id'],
                        'timestamp' => date('Y-m-d H:i:s.u')
                    ]);
                    
                    // Forward mark to all clients in the room
                    foreach ($this->clientTable as $clientFd => $info) {
                        if ($info['room_id'] === $clientInfo['room_id'] && $clientFd !== $fd) {
                            $server->push($clientFd, json_encode($data));
                        }
                    }
                    break;
                default:
                    Log::debug("[SERVER] Unhandled message type: {$type}", [
                        'room' => $clientInfo['room_id'] ?? null,
                        'message' => $data
                    ]);
            }
        } catch (\Exception $e) {
            $this->error("[SERVER] Error handling message: " . $e->getMessage());
            Log::error("[SERVER] Error handling message", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'message' => $frame->data
            ]);
        }
    }

    private function handleFromWebClientMessage(Server $server, int $fd, array $data)
    {
        Log::info("[SERVER] Received WebClient message***********", [
            'timestamp' => date('Y-m-d H:i:s.u'),
            'fd' => $fd,
            'data' => array_keys($data)
        ]);

        $clientInfo = $this->clientTable->get($fd);
        if(!$clientInfo)
        {
            Log::error("[SERVER] No client info found for WebClient message");
            return;
        }

        $user_id = $clientInfo['user_id'];

        switch($data['type'])
        {

            case 'add_assistant_to_room':
                
                $this->info("[SERVER] Adding assistant to room");
                $assistantId = $data['assistant_id'];
                $room = $data['room'];

                if($user_id){
                    $user = User::find($user_id);
                    if($clientInfo['type'] == 'webclient')
                    {
                        $this->addAssistantToRoom($server, $fd, $assistantId, $room, $user, 'pcm16');
                    }
                    else{
                        $this->addAssistantToRoom($server, $fd, $assistantId, $room, $user);
                    }
                }
                else{ 
                    if($clientInfo['type'] == 'webclient')
                    {
                        $this->addAssistantToRoom($server, $fd, $assistantId, $room, null, 'pcm16');
                    }
                    else{
                        $this->addAssistantToRoom($server, $fd, $assistantId, $room, null);
                    }
                }


                return true;
                break;



            case 'start_assistant_chat':
                $assistantId = $data['assistant_id'];
                $voice_enabled = $data['voice_enabled'];

                $user = User::find($user_id);

                $this->startAssistantChat($server, $fd, $assistantId, $user, $voice_enabled);

                $room = 'webclient_'.$fd.'_assistant_'.$assistantId;

                //send a message to the client to let them know the assistant has been started
                $server->push($fd, json_encode([
                    'type' => 'assistant_chat_started',
                    'assistant_id' => $assistantId,
                    'voice_enabled' => $voice_enabled,
                    'room' => $room,
                ]));
               
                return true;
                break;
            case 'join':
               
                return true;
                break;
            case 'message':
               
                return true;
                break;
        }


        return false;

    }   
    
    private function handleFromOpenaiMessage(Server $server, int $fd, array $data)
    {
        $type = $data['type'] ?? '';
        if ($type !== 'response.audio.delta'
            && $type !== 'response.output_audio.delta'
            && $type !== 'response.audio_transcript.delta'
            && $type !== 'response.output_audio_transcript.delta'
        ) {
            Log::info("[SERVER] Received OpenAI message***********", [
                'timestamp' => date('Y-m-d H:i:s.u'),
                'fd' => $fd,
                'type' => $type,
                'data' => array_keys($data)
            ]);
        }

        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            Log::error("[SERVER] No client info found for OpenAI message");
            return;
        }

        $room = $this->tableString($clientInfo['room_id'] ?? '');
        if (!$room) {
            Log::error("[SERVER] No room found for OpenAI message");
            return;
        }

        $this->roomTable->set($room, [
            'last_activity' => time()
        ]);

        if (in_array($type, ['response.audio.delta', 'response.output_audio.delta'], true) && !empty($data['delta'])) {
            foreach ($this->clientTable as $clientFd => $info) {
                $infoType = $this->tableString($info['type'] ?? '');
                if ($this->tableString($info['room_id'] ?? '') === $room
                    && ($infoType === 'twilio' || $infoType === 'twilio_inbound')
                ) {
                    $this->sendAudioToTwilio($server, $clientFd, $data['delta'], $info['stream_sid'] ?? '');
                }
            }
        }

        $webPayload = $data;
        if (in_array($type, ['response.audio.delta', 'response.output_audio.delta'], true)) {
            $phoneAudio = $this->roomHasType($room, 'twilio_inbound') || $this->roomHasType($room, 'twilio');
            $webPayload['format'] = $phoneAudio ? 'g711_ulaw' : 'pcm16';
            $webPayload['sample_rate'] = $phoneAudio ? 8000 : 24000;
        }

        foreach ($this->clientTable as $clientFd => $info) {
            if ($clientFd == $fd) {
                continue;
            }

            if ($this->tableString($info['type'] ?? '') === 'webclient'
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                $server->push($clientFd, json_encode($webPayload));
            }
            if (in_array($this->tableString($info['type'] ?? ''), ['remote_richbot', 'dashboard'], true)
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                $server->push($clientFd, json_encode($webPayload));
            }
        }
    }
    
    private function handleFromTwilioMediaMessage(Server $server, int $fd, array $data)
    {
        if($this->debug)
        {
            Log::info("[SERVER] handleFromTwilioMediaMessage", [
                'stream_sid' => $data['streamSid'] ?? null,
                'payload_size' => isset($data['media']['payload']) ? strlen($data['media']['payload']) : 0,
                'data' => $data
            ]);
        }

        if (!isset($data['streamSid']) || !isset($data['media']['payload'])) {
            Log::error("[SERVER] Invalid Twilio media message format", [
                'data' => $data
            ]);
            return;
        }

        $streamSid = $this->tableString($data['streamSid'] ?? '');

        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            Log::error("[SERVER] No client info found for fd", ['fd' => $fd]);
            return;
        }

        // Log incoming Twilio message
        $this->logTwilioIncoming($streamSid, $data);

        $storedSid = $this->tableString($clientInfo['stream_sid'] ?? '');
        if ($streamSid && $streamSid !== $storedSid) {
            $clientInfo['stream_sid'] = $streamSid;
            $this->storeClient($fd, $clientInfo);
            Log::info("[SERVER] Stream SID updated for Twilio client", [
                'stream_sid' => $streamSid,
                'fd' => $fd,
            ]);
            if ($this->isTwilioStreamSid($streamSid)) {
                $this->flushPendingTwilioAudio($server, $fd, $streamSid);
                $this->notifyRoomTwilioStreamStarted(
                    $server,
                    $this->tableString($clientInfo['room_id'] ?? ''),
                    $streamSid,
                    $data['start']['callSid'] ?? null
                );
            }
        }
        
        $room = $clientInfo['room_id'];
        if (!$room) {
            Log::error("[SERVER] No room ID found for client", ['fd' => $fd]);
            return;
        }

        // First, try to route to other Twilio clients in the same room
        $twilioClientFound = false;
        foreach ($this->clientTable as $clientFd => $info) {
            if ($clientFd != $fd && 
                ($info['type'] === 'twilio' || $info['type'] === 'twilio_inbound') && 
                $info['room_id'] === $room) {
                
                if($this->debug)
                {
                    Log::info("[AUDIO FLOW] Twilio → Twilio", [
                        'room' => $room,
                        'bytes' => strlen($data['media']['payload']),
                        'from_fd' => $fd,
                        'to_fd' => $clientFd,
                        'stream_sid' => $info['stream_sid']
                    ]);
                }

                $this->sendAudioToTwilio($server, $clientFd, $data['media']['payload'], $info['stream_sid'] ?? '');
                $twilioClientFound = true;
            }
        }
        
        // If no Twilio clients found, route to OpenAI client
        if (!$twilioClientFound) {
            foreach ($this->clientTable as $clientFd => $info) {
                if ($info['type'] === 'openai' && $info['room_id'] === $room) {
                    if($this->debug)
                    {
                        Log::info("[AUDIO FLOW] Twilio → OpenAI", [
                            'room' => $room,
                            'bytes' => strlen($data['media']['payload']),
                            'from_fd' => $fd,
                            'to_fd' => $clientFd
                        ]);
                    }

                    try {
                        $mediaMessage = [
                            'type' => 'input_audio_buffer.append',
                            'audio' => $data['media']['payload'],
                        ];
                        
                        $success = $server->push($clientFd, json_encode($mediaMessage));
                        
                        if (!$success) {
                            Log::error("[SERVER] Failed to push audio to OpenAI client", [
                                'fd' => $clientFd,
                                'room' => $room
                            ]);
                        }
                    } catch (\Exception $e) {
                        Log::error("[SERVER] Error processing Twilio media message", [
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString()
                        ]);
                    }
                    break;
                }
            }
        }

        $this->pushToRoomClients($server, $this->tableString($room), [
            'type' => 'monitor.audio',
            'delta' => $data['media']['payload'],
            'format' => 'g711_ulaw',
            'sample_rate' => 8000,
            'source' => 'phone',
        ], ['webclient', 'monitor']);
    }

    private function validateTwilioMessage($message) {
        if (!is_array($message)) {
            Log::error("[TWILIO VALIDATION] Message is not an array");
            return false;
        }

        // Required fields
        if (!isset($message['event']) || $message['event'] !== 'media') {
            Log::error("[TWILIO VALIDATION] Missing or invalid event field");
            return false;
        }

        if (!isset($message['streamSid']) || !is_string($message['streamSid'])) {
            //Log::error("[TWILIO VALIDATION] Missing or invalid streamSid");
            return false;
        }

        if (!isset($message['media']) || !is_array($message['media'])) {
            Log::error("[TWILIO VALIDATION] Missing or invalid media object");
            return false;
        }

        if (!isset($message['media']['payload']) || !is_string($message['media']['payload'])) {
            Log::error("[TWILIO VALIDATION] Missing or invalid media payload");
            return false;
        }

        // Validate streamSid format: Media Stream SIDs are MZ..., Call SIDs are CA...
        $streamSid = $this->tableString($message['streamSid']);
        if (!preg_match('/^MZ[a-zA-Z0-9]{32}$/', $streamSid)) {
            Log::error("[TWILIO VALIDATION] Invalid streamSid format", [
                'streamSid' => $streamSid
            ]);
            return false;
        }

        return true;
    }

    private function handleFromOpenaiMediaMessage(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            Log::error("[SERVER] No client info found for OpenAI media message");
            return;
        }

        $room = $this->tableString($clientInfo['room_id'] ?? '');
        if (!$room) {
            Log::error("[SERVER] No room found for OpenAI media message");
            return;
        }

        $twilioClientFound = false;
        foreach ($this->clientTable as $clientFd => $info) {
            $infoType = $this->tableString($info['type'] ?? '');
            if (($infoType === 'twilio' || $infoType === 'twilio_inbound') && $this->tableString($info['room_id'] ?? '') === $room) {
                $twilioClientFound = true;
                if($this->debug)
                {
                    Log::info("[AUDIO FLOW] OpenAI → Twilio", [
                        'room' => $room,
                        'bytes' => strlen($data['media']['payload']),
                        'from_fd' => $fd,
                        'to_fd' => $clientFd,
                        'stream_sid' => $this->tableString($info['stream_sid'] ?? ''),
                    ]);
                }

                $this->sendAudioToTwilio($server, $clientFd, $data['media']['payload'], $info['stream_sid'] ?? '');
            }
        }

        if (!$twilioClientFound) {
            if($this->debug)
            {   
                Log::error("[AUDIO FLOW] No Twilio client found in room", [
                    'room' => $room,
                    'openai_client_fd' => $fd
                ]);
            }
        }
    }

    private function logTwilioIncoming(string $streamSid, array $data)
    {
        $timestamp = date('Y-m-d_H:i:s.u');
        $logFile = storage_path('logs/twilio_incoming.log');
        
        $logData = [
            'timestamp' => $timestamp,
            'stream_sid' => $streamSid,
            'payload_size' => strlen($data['media']['payload'] ?? ''),
            'event' => $data['event'] ?? 'unknown',
            'has_payload' => !empty($data['media']['payload'])
        ];

        file_put_contents($logFile, json_encode($logData) . "\n", FILE_APPEND);
    }

    private function logTwilioOutgoing(string $streamSid, array $data)
    {
        $timestamp = date('Y-m-d_H:i:s.u');
        $logFile = storage_path('logs/twilio_outgoing.log');
        
        $logData = [
            'timestamp' => $timestamp,
            'stream_sid' => $streamSid,
            'payload_size' => strlen($data['media']['payload'] ?? ''),
            'event' => $data['event'] ?? 'unknown',
            'has_payload' => !empty($data['media']['payload'])
        ];

        file_put_contents($logFile, json_encode($logData) . "\n", FILE_APPEND);
    }

    private function handleMediaDataMessage(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            return;
        }

        $room = $clientInfo['room_id'];
        if (!$room) {
            return;
        }

        // Only handle media_data from OpenAI source
        if (isset($data['source']) && $data['source'] === 'openai') {
            foreach ($this->clientTable as $clientFd => $info) {
                if ($info['type'] === 'twilio' && $info['room_id'] === $room) {
                    if($this->debug)
                    {
                        Log::info("[AUDIO FLOW] OpenAI → Twilio", [
                            'room' => $room,
                            'bytes' => strlen($data['data']),
                            'from_fd' => $fd,
                            'to_fd' => $clientFd
                        ]);
                    }

                    $mediaMessage = [
                        'event' => 'media',
                        'streamSid' => $info['stream_sid'],
                        'media' => [
                            'payload' => $data['data']
                        ]
                    ];
                    
                    $server->push($clientFd, json_encode($mediaMessage));
                    break;
                }
            }
        }
    }

    private function handleTranscriptDelta(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo || $clientInfo['type'] !== 'openai') {
            return;
        }

        $room = $clientInfo['room_id'];
        if (!$room) {
            return;
        }

        // Forward to Twilio client
        foreach ($this->clientTable as $clientFd => $info) {
            if ($info['type'] === 'twilio' && $info['room_id'] === $room) {
                $textMessage = [
                    'type' => 'message',
                    'message' => $data['delta'] ?? ''
                ];
                $server->push($clientFd, json_encode($textMessage));
                break;
            }
        }

        // Forward to dashboard
        foreach ($this->clientTable as $clientFd => $info) {
            if ($info['type'] === 'dashboard' && $info['room_id'] === $room) {
                $server->push($clientFd, json_encode([
                    'type' => 'transcript_delta',
                    'delta' => $data['delta'] ?? ''
                ]));
                break;
            }
        }
    }

    private function handleTranscriptComplete(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo || $clientInfo['type'] !== 'openai') {
            return;
        }

        $room = $this->tableString($clientInfo['room_id'] ?? '');
        $transcript = (string) ($data['transcript'] ?? '');
        $payload = [
            'type' => 'transcript_complete',
            'transcript' => $transcript,
        ];

        foreach ($this->clientTable as $clientFd => $info) {
            $infoType = $this->tableString($info['type'] ?? '');
            if ($this->tableString($info['room_id'] ?? '') !== $room) {
                continue;
            }
            if ($infoType === 'twilio') {
                $server->push($clientFd, json_encode([
                    'type' => 'message',
                    'message' => $transcript,
                ]));
            }
            if (in_array($infoType, ['dashboard', 'remote_richbot'], true)) {
                $server->push($clientFd, json_encode($payload));
            }
        }

        foreach ($this->clientTable as $clientFd => $info) {
            if ($this->tableString($info['type'] ?? '') === 'remote_richbot'
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                try {
                    $hits = app(RemoteRichbotKeywordService::class)->handleTranscript(
                        $this->tableString($info['device_id'] ?? ''),
                        $transcript
                    );
                    foreach ($hits as $hit) {
                        $this->injectAssistantUserText($server, $room, (string) ($hit['text'] ?? $transcript));
                    }
                } catch (\Throwable $e) {
                    Log::warning('[SERVER] Keyword match failed', ['error' => $e->getMessage()]);
                }
                break;
            }
        }
    }

    private function injectAssistantUserText(Server $server, string $room, string $text): void
    {
        $text = trim($text);
        if ($room === '' || $text === '') {
            return;
        }
        $item = [
            'type' => 'conversation.item.create',
            'item' => [
                'type' => 'message',
                'role' => 'user',
                'content' => [
                    ['type' => 'input_text', 'text' => $text],
                ],
            ],
        ];
        $create = ['type' => 'response.create'];
        foreach ($this->clientTable as $clientFd => $info) {
            if ($this->tableString($info['type'] ?? '') === 'openai'
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                $server->push($clientFd, json_encode($item));
                $server->push($clientFd, json_encode($create));
            }
        }
    }

    private function handleConversationItemCreate(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo || $clientInfo['type'] !== 'openai') {
            return;
        }

        if (isset($data['item']) && $data['item']['type'] === 'text') {
            // Find Twilio client in the same room
            foreach ($this->clientTable as $clientFd => $info) {
                if ($info['type'] === 'twilio' && $info['room_id'] === $clientInfo['room_id']) {
                    $textMessage = [
                        'type' => 'message',
                        'message' => $data['item']['text']
                    ];
                    
                    $server->push($clientFd, json_encode($textMessage));
                    break;
                }
            }
        }
    }

    private function handleMediaMessage(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo || $clientInfo['type'] !== 'twilio') {
            Log::debug("[SERVER] Media message from non-Twilio client: " . json_encode($data));
            return;
        }

        if($clientInfo['stream_sid'] != false && $data['streamSid'] == false)
        {
            $data['streamSid'] = $clientInfo['stream_sid'];            
        }


        // Find OpenAI client in the same room
        foreach ($this->clientTable as $clientFd => $info) {

            if ($info['room_id'] === $clientInfo['room_id'] && $clientInfo['device_id'] != $info['device_id']) {
                if($this->debug)
                {
                    Log::debug("[SERVER] Twilio Media -> OpenAI: " . strlen($data['media']['payload']) . " bytes", [
                        'room' => $clientInfo['room_id'],
                        'from_fd' => $fd,
                        'to_fd' => $clientFd
                    ]);
                }
                
                $server->push($clientFd, json_encode($data));
                break;
            }
        }
    }

    private function handleAudioDelta(Server $server, int $fd, array $data)
    {
        if($this->debug)
        {
            Log::info("[SERVER] Processing OpenAI audio delta", [
                'data' => $data,
                'timestamp' => date('Y-m-d H:i:s.u'),
                'fd' => $fd
            ]);
        }

        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo || $clientInfo['type'] !== 'openai') {
            Log::error("[SERVER] Invalid client for audio delta", [
                'client_type' => $clientInfo['type'] ?? 'unknown',
                'fd' => $fd,
                'client_info' => $clientInfo
            ]);
            return;
        }

        $room = $this->tableString($clientInfo['room_id'] ?? '');
        if (!$room) {
            Log::error("[SERVER] No room found for audio delta", [
                'fd' => $fd,
                'client_info' => $clientInfo
            ]);
            return;
        }

        // Find Twilio client in the same room
        foreach ($this->clientTable as $clientFd => $info) {
            $infoType = $this->tableString($info['type'] ?? '');
            if (($infoType === 'twilio' || $infoType === 'twilio_inbound') && $this->tableString($info['room_id'] ?? '') === $room) {

                if($this->debug)
                {
                    Log::info("[AUDIO FLOW] OpenAI Delta → Twilio", [
                        'room' => $room,
                        'bytes' => strlen($data['delta']),
                        'from_fd' => $fd,
                        'to_fd' => $clientFd,
                        'stream_sid' => $this->tableString($info['stream_sid'] ?? ''),
                    'timestamp' => date('Y-m-d H:i:s.u'),
                    'client_info' => [
                        'from' => $clientInfo,
                        'to' => $info
                        ]
                    ]);
                }

                $this->sendAudioToTwilio($server, $clientFd, $data['delta'], $info['stream_sid'] ?? '');
            }
        }
    }

    private function handleTextDelta(Server $server, int $fd, array $data)
    {
        // Handle text delta if needed
        Log::info("[SERVER] Delta received: " . ($data['delta'] ?? ''));
    }

    private function handleTextDone(Server $server, int $fd, array $data)
    {
        // Handle text completion if needed
        Log::info("[SERVER] Text completion received: " . ($data['text'] ?? ''));
    }

    private function handleAudioDone(Server $server, int $fd, array $data)
    {
        // Handle audio completion if needed
        Log::info("[SERVER] Audio completion received");
    }

    private function handlePing(Server $server, int $fd)
    {
        $server->push($fd, json_encode([
            'type' => 'pong',
            'time' => time()
        ]));
    }

    private function handleClose(Server $server, int $fd)
    {
        unset($this->pendingTwilioAudio[$fd]);
        $clientInfo = $this->clientTable->get($fd);
        if ($clientInfo) {
            $this->info("[SERVER] Client disconnected: {$clientInfo['device_id']}");
            if ($this->tableString($clientInfo['type'] ?? '') === 'remote_richbot') {
                $this->touchRemoteRichbot($this->tableString($clientInfo['device_id'] ?? ''), 'offline');
            }
            
            // If this client has a monitor, close the monitor connection
            if (isset($clientInfo['monitor_fd']) && $clientInfo['monitor_fd']) {
                $monitorFd = $clientInfo['monitor_fd'];
                $monitorInfo = $this->clientTable->get($monitorFd);
                
                if ($monitorInfo) {
                    Log::info("[SERVER] Closing monitor connection", [
                        'monitor_fd' => $monitorFd,
                        'monitored_client' => $clientInfo['device_id']
                    ]);
                    
                    // Close the monitor connection
                    $server->close($monitorFd);
                    
                    // Update conversation path state if this was a monitored call
                    if (isset($clientInfo['conversation_id'])) {
                        $conversation = \App\Models\Conversation::find($clientInfo['conversation_id']);
                        if ($conversation && isset($conversation->path_state['monitor_call'])) {
                            $pathState = $conversation->path_state;
                            unset($pathState['monitor_call']);
                            $conversation->path_state = $pathState;
                            $conversation->save();
                            
                            Log::info("[SERVER] Updated conversation path state after monitor disconnect", [
                                'conversation_id' => $clientInfo['conversation_id']
                            ]);
                        }
                    }
                }
            }
            
            // If this is a monitor, clear monitor_fd from any clients it was monitoring
            if ($clientInfo['type'] === 'monitor') {
                foreach ($this->clientTable as $targetFd => $targetInfo) {
                    if ($targetInfo['monitor_fd'] === $fd) {
                        $targetInfo['monitor_fd'] = 0;
                        $this->storeClient($targetFd, $targetInfo);
                        $this->info("[SERVER] Removed monitor {$fd} from client {$targetFd}");
                    }
                }
            }
            
            // Remove client from room
            if ($clientInfo['room_id']) {
                $room = $clientInfo['room_id'];
                $leftType = $this->tableString($clientInfo['type'] ?? '');
                if ($leftType === 'teleprompter') {
                    $this->teleprompterRooms()->markHostOffline($this->teleprompterCodeFromClient($clientInfo));
                }
                $roomInfo = $this->roomTable->get($room);
                if ($roomInfo) {
                    $clients = json_decode($roomInfo['clients'], true);
                    unset($clients[$fd]);
                    
                    // Check if room is now empty
                    if (empty($clients)) {
                        Log::info("[SERVER] Room is now empty, cleaning up", ['room' => $room]);
                        $this->roomTable->del($room);
                    } else {
                        $this->roomTable->set($room, [
                            'name' => $room,
                            'created_at' => $roomInfo['created_at'],
                            'last_activity' => time(),
                            'clients' => json_encode($clients)
                        ]);
                        $leftType = $this->tableString($clientInfo['type'] ?? '');
                        if ($leftType === 'teleprompter' || $leftType === 'teleprompter_control') {
                            foreach ($clients as $clientFd) {
                                $server->push($clientFd, json_encode([
                                    'type' => 'user_left',
                                    'room' => $room,
                                    'user' => $fd,
                                    'member_type' => $leftType,
                                    'member_name' => $this->tableString($clientInfo['device_id'] ?? ''),
                                ]));
                            }
                        }
                    }
                }
            }
            
            // If it's a twilio_inbound client, close the assistant and tell monitors the call ended
            if ($this->tableString($clientInfo['type'] ?? '') === 'twilio_inbound' && $clientInfo['room_id']) {
                $this->endRoomCall($server, $clientInfo['room_id'], 'Call ended', $fd);
            }
            
            // If it's a webclient, disconnect other room members
            if ($clientInfo['type'] === 'webclient' && $clientInfo['room_id']) {
                $room = $clientInfo['room_id'];
                
                // Find and close connections for other clients in the same room
                foreach ($this->clientTable as $otherFd => $otherClient) {
                    if ($otherFd != $fd && $otherClient['room_id'] === $room) {
                        Log::info("[SERVER] Closing connection for room member", [
                            'room' => $room,
                            'client_type' => $otherClient['type'],
                            'client_id' => $otherClient['device_id']
                        ]);
                        $server->close($otherFd);
                    }
                }
            }

            // Remove client from table
            $this->clientTable->del($fd);
        }
    }

    private function handleStartCall(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo || $clientInfo['type'] !== 'dashboard' || empty($clientInfo['user_id'])) {
            return;
        }

        $phoneNumber = $data['phone_number'] ?? null;
        if (!$phoneNumber) {
            $this->error("[SERVER] No phone number provided");
            return;
        }

        // Generate a unique room ID
        $room = uniqid('call_');
        
        // Update dashboard client with room ID
        $clientInfo['room_id'] = $room;
        $this->storeClient($fd, $clientInfo);

        // Start the call relay process
        $process = new \Symfony\Component\Process\Process([
            'php', 'artisan', 'bare:call', $phoneNumber, '22'
        ]);
        $process->start();

        // Notify dashboard of call status
        $server->push($fd, json_encode([
            'type' => 'call_status',
            'status' => 'initiated',
            'room' => $room
        ]));
    }

    private function handleEndCall(Server $server, int $fd)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            Log::error("[SERVER] No client info found for fd: {$fd}");
            return;
        }

        $room = $clientInfo['room_id'];
        if (!$room) {
            Log::error("[SERVER] No room found for client", [
                'fd' => $fd,
                'client_info' => $clientInfo
            ]);
            return;
        }

        Log::info("[SERVER] Handling end call", [
            'room' => $room,
            'client_type' => $clientInfo['type'],
            'client_id' => $clientInfo['device_id'] ?? 'unknown'
        ]);

        $this->pushToRoomClients($server, $this->tableString($room), [
            'type' => 'call_ended',
            'reason' => 'Call ended',
            'room' => $this->tableString($room),
        ], ['webclient', 'monitor', 'dashboard']);

        // Find and close all connections in the room
        foreach ($this->clientTable as $clientFd => $info) {
            if ($info['room_id'] === $room) {
                Log::info("[SERVER] Closing connection for room member", [
                    'room' => $room,
                    'client_type' => $info['type'],
                    'client_id' => $info['device_id'] ?? 'unknown'
                ]);
                $server->close($clientFd);
            }
        }

        // Clean up room data
        if ($this->roomTable->exists($room)) {
            $this->roomTable->del($room);
            Log::info("[SERVER] Room deleted", ['room' => $room]);
        }
    }

    private function handleMuteCall(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo || $clientInfo['type'] !== 'dashboard') {
            return;
        }

        $room = $clientInfo['room_id'];
        if (!$room) {
            return;
        }

        $muted = $data['muted'] ?? false;

        // Find Twilio client and send mute command
        foreach ($this->clientTable as $clientFd => $info) {
            if ($info['type'] === 'twilio' && $info['room_id'] === $room) {
                $server->push($clientFd, json_encode([
                    'type' => 'mute',
                    'muted' => $muted
                ]));
                break;
            }
        }
    }

    private function handleInputAudioBufferAppend(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            Log::error("[SERVER] No client info found for audio buffer append", [
                'fd' => $fd,
            ]);
            return;
        }

        $room = $this->tableString($clientInfo['room_id'] ?? '');
        if ($room === '') {
            Log::error("[SERVER] No room found for audio buffer append", [
                'fd' => (int) $fd,
            ]);
            return;
        }

        $audio = $data['audio'] ?? null;
        if (!is_string($audio) || $audio === '') {
            return;
        }

        $fromType = $this->tableString($clientInfo['type'] ?? '');
        $phoneInRoom = $this->roomHasType($room, 'twilio_inbound') || $this->roomHasType($room, 'twilio');

        if ($fromType === 'webclient' && $phoneInRoom) {
            $ulaw = $this->pcm16_24k_to_ulaw_8k($audio);
            if ($ulaw === null) {
                return;
            }
            foreach ($this->clientTable as $clientFd => $info) {
                $infoType = $this->tableString($info['type'] ?? '');
                if ($this->tableString($info['room_id'] ?? '') !== $room) {
                    continue;
                }
                if ($infoType === 'twilio' || $infoType === 'twilio_inbound') {
                    $this->sendAudioToTwilio($server, $clientFd, $ulaw, $info['stream_sid'] ?? '');
                }
            }
            $audio = $ulaw;
        }

        foreach ($this->clientTable as $clientFd => $info) {
            if ((int) $clientFd === (int) $fd) {
                continue;
            }
            if ($this->tableString($info['type'] ?? '') === 'openai'
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                $server->push($clientFd, json_encode([
                    'type' => 'input_audio_buffer.append',
                    'audio' => $audio,
                ]));
            }
            if ($fromType === 'remote_richbot'
                && $this->tableString($info['type'] ?? '') === 'dashboard'
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                $server->push($clientFd, json_encode([
                    'type' => 'device_media',
                    'media_type' => 'audio',
                    'format' => 'pcm16',
                    'sample_rate' => 24000,
                    'device_id' => $this->tableString($clientInfo['device_id'] ?? ''),
                    'data' => $audio,
                ]));
            }
        }
    }

    private function pcm16_24k_to_ulaw_8k(string $base64): ?string
    {
        $pcm = base64_decode($base64, true);
        if ($pcm === false || $pcm === '') {
            return null;
        }
        if ((strlen($pcm) % 2) === 1) {
            $pcm = substr($pcm, 0, -1);
        }

        $samples = unpack('s*', $pcm);
        if (!$samples) {
            return null;
        }

        $ulaw = '';
        $count = count($samples);
        for ($i = 1; $i <= $count; $i += 3) {
            $ulaw .= chr($this->linearToMulaw((int) $samples[$i]));
        }

        return base64_encode($ulaw);
    }

    private function linearToMulaw(int $sample): int
    {
        $bias = 0x84;
        $clip = 32635;
        $sign = 0;
        if ($sample < 0) {
            $sign = 0x80;
            $sample = -$sample;
        }
        $sample = min($sample, $clip);
        $sample += $bias;

        $exponent = 7;
        for ($mask = 0x4000; $mask > 0; $mask >>= 1) {
            if ($sample >= $mask) {
                break;
            }
            $exponent--;
        }

        $mantissa = ($sample >> ($exponent + 3)) & 0x0F;
        return (~($sign | ($exponent << 4) | $mantissa)) & 0xFF;
    }

    private function handleResponseCreate(Server $server, int $fd, array $data)
    {
        // Handle response creation if needed
        Log::debug("[SERVER] Response create received", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null
        ]);
    }

    private function handleRateLimitsUpdated(Server $server, int $fd, array $data)
    {
        // Handle rate limits update if needed
        Log::debug("[SERVER] Rate limits updated", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'limits' => $data['rate_limits'] ?? []
        ]);
    }

    private function handleResponseOutputItemAdded(Server $server, int $fd, array $data)
    {
        // Handle response output item added if needed
        Log::debug("[SERVER] Output item added", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'item' => $data['item'] ?? null
        ]);
    }

    private function handleConversationItemCreated(Server $server, int $fd, array $data)
    {
        // Handle conversation item created if needed
        Log::debug("[SERVER] Item created", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'item' => $data['item'] ?? null
        ]);
    }

    private function handleResponseContentPartAdded(Server $server, int $fd, array $data)
    {
        // Handle response content part added if needed
        Log::debug("[SERVER] Content part added", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'part' => $data['part'] ?? null
        ]);
    }

    private function handleResponseContentPartDone(Server $server, int $fd, array $data)
    {
        // Handle response content part done if needed
        Log::debug("[SERVER] Content part done", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'part' => $data['part'] ?? null
        ]);
    }

    private function handleResponseOutputItemDone(Server $server, int $fd, array $data)
    {
        // Handle response output item done if needed
        Log::debug("[SERVER] Output item done", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'item' => $data['item'] ?? null
        ]);
    }

    private function handleSessionCreated(Server $server, int $fd, array $data)
    {
        // Handle session created if needed
        Log::debug("[SERVER] Session created", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'session' => $data['session'] ?? null
        ]);
    }

    private function handleSessionUpdated(Server $server, int $fd, array $data)
    {
        // Handle session updated if needed
        Log::debug("[SERVER] Session updated", [
            'room' => $this->clientTable->get($fd)['room_id'] ?? null,
            'session' => $data['session'] ?? null
        ]);
    }

    private function handleRequestServerData(Server $server, int $fd)
    {
        $clientData = [];
        foreach ($this->clientTable as $clientFd => $info) {
            $clientData[] = [
                'fd' => $clientFd,
                'device_id' => $info['device_id'],
                'type' => $info['type'],
                'room_id' => $info['room_id'],
                'last_seen' => $info['last_seen'],
                'services' => json_decode($info['services'], true),
                'status' => $info['status'],
                'stream_sid' => $info['stream_sid'],
                'api_token' => $info['api_token']
            ];
        }

        $roomData = [];
        foreach ($this->roomTable as $roomId => $info) {
            $roomData[$roomId] = [
                'name' => $info['name'] ?? $roomId,
                'created_at' => $info['created_at'] ?? null,
                'last_activity' => $info['last_activity'] ?? null,
                'clients' => $info['clients'] ?? '[]',
                'status' => 'active',
            ];
        }

        $response = [
            'type' => 'server_data',
            'clients' => $clientData,
            'rooms' => $roomData,
        ];

        $server->push($fd, json_encode($response));
    }

    private function handleClearMessage(Server $server, int $fd, array $data)
    {
        $clientInfo = $this->clientTable->get($fd);
        if (!$clientInfo) {
            Log::error("[SERVER] No client info found for clear message");
            return;
        }

        $room = $clientInfo['room_id'];
        if (!$room) {
            Log::error("[SERVER] No room found for clear message");
            return;
        }

        // Find Twilio client in the same room
        foreach ($this->clientTable as $clientFd => $info) {
            if (($info['type'] === 'twilio' || $info['type'] === 'twilio_inbound') && $info['room_id'] === $room) {
                if($this->debug)
                {
                    Log::info("[SERVER] Forwarding clear message to Twilio", [
                        'room' => $room,
                        'from_fd' => $fd,
                        'to_fd' => $clientFd,
                        'stream_sid' => $info['stream_sid']
                    ]);
                }

                $clearMessage = [
                    'event' => 'clear',
                    'streamSid' => $this->tableString($info['stream_sid']),
                ];

                $server->push($clientFd, json_encode($clearMessage));
                break;
            }
        }
    }

    private function cleanupEmptyRooms()
    {
        foreach ($this->roomTable as $roomId => $roomInfo) {
            $clients = json_decode($roomInfo['clients'], true);
            if (empty($clients)) {
                Log::info("[SERVER] Cleaning up empty room", ['room' => $roomId]);
                $this->roomTable->del($roomId);
                unset($this->lastVisionAt[$roomId]);
            }
        }
    }

    private function handleTeleprompterConnection(Server $server, $fd, $ticket = null): void
    {
        if (! $ticket) {
            Log::warning('[SERVER] Teleprompter missing ticket', ['fd' => $fd]);
            $server->disconnect($fd, 1008, 'Authentication failed');
            return;
        }

        $payload = Cache::get('teleprompter_ticket:'.$ticket);
        if (! is_array($payload) || empty($payload['room']) || empty($payload['role'])) {
            Log::warning('[SERVER] Teleprompter ticket invalid', ['fd' => $fd]);
            $server->disconnect($fd, 1008, 'Authentication failed');
            return;
        }

        $role = ($payload['role'] ?? '') === 'control' ? 'control' : 'host';
        $type = $role === 'control' ? 'teleprompter_control' : 'teleprompter';
        $room = $this->tableString($payload['room'] ?? '');
        if ($room === '') {
            $server->disconnect($fd, 1008, 'Authentication failed');
            return;
        }

        $this->storeClient($fd, [
            'device_id' => substr($type.'_'.$fd, 0, 64),
            'type' => $type,
            'assistant_id' => '',
            'room_id' => $room,
            'api_token' => '',
            'user_id' => (int) ($payload['user_id'] ?? 0),
            'conversation_id' => '',
            'last_seen' => time(),
            'services' => json_encode([
                'role' => $role,
                'code' => $this->tableString($payload['code'] ?? ''),
            ]),
            'status' => 'connected',
        ]);
        $this->joinRoom($server, $fd, $room);
        if ($role === 'host') {
            $this->teleprompterRooms()->markHostOnline((string) ($payload['code'] ?? ''));
        }
        $this->info("[SERVER] Teleprompter {$role} joined room: {$room}");
    }

    private function handleTeleprompterMessage(Server $server, int $fd, array $data): void
    {
        $clientInfo = $this->clientTable->get($fd);
        if (! $clientInfo) {
            return;
        }

        $msgType = $data['type'] ?? '';
        if ($msgType === 'ping') {
            $this->handlePing($server, $fd);
            return;
        }

        $fromType = $this->tableString($clientInfo['type'] ?? '');
        $room = $this->tableString($clientInfo['room_id'] ?? '');
        if ($room === '') {
            return;
        }

        if ($msgType === 'teleprompter_control') {
            if ($fromType !== 'teleprompter_control') {
                return;
            }
            $action = $data['action'] ?? '';
            if (! in_array($action, ['next', 'back', 'listen', 'auto_follow', 'sync'], true)) {
                return;
            }
            if ($action === 'sync') {
                $this->pushToRoomClients($server, $room, [
                    'type' => 'teleprompter_control',
                    'action' => 'sync',
                ], ['teleprompter']);
                return;
            }
            $payload = [
                'type' => 'teleprompter_control',
                'action' => $action,
            ];
            if (array_key_exists('on', $data)) {
                $payload['on'] = (bool) $data['on'];
            }
            $this->pushToRoomClients($server, $room, $payload, ['teleprompter']);
            return;
        }

        if ($msgType === 'teleprompter_state') {
            if ($fromType !== 'teleprompter') {
                return;
            }
            $index = (int) ($data['index'] ?? 0);
            $total = (int) ($data['total'] ?? 0);
            $state = [
                'type' => 'teleprompter_state',
                'index' => $index,
                'total' => $total,
                'name' => (string) ($data['name'] ?? ''),
                'listening' => (bool) ($data['listening'] ?? false),
                'starting' => (bool) ($data['starting'] ?? false),
                'auto_follow' => (bool) ($data['auto_follow'] ?? false),
                'has_script' => (bool) ($data['has_script'] ?? false),
                'error' => (string) ($data['error'] ?? ''),
            ];
            $this->pushToRoomClients($server, $room, $state, ['teleprompter_control']);
            $code = $this->teleprompterCodeFromClient($clientInfo);
            if ($code !== '') {
                $this->teleprompterRooms()->updateState($code, $index, $total, $data['name'] ?? null);
            }
        }
    }

    private function teleprompterRooms(): TeleprompterRoomService
    {
        return app(TeleprompterRoomService::class);
    }

    private function teleprompterCodeFromClient(array $clientInfo): string
    {
        $services = json_decode($clientInfo['services'] ?? '', true);
        if (is_array($services) && ! empty($services['code'])) {
            return $this->tableString($services['code']);
        }
        $room = $this->tableString($clientInfo['room_id'] ?? '');
        if (str_starts_with($room, 'tp_')) {
            return substr($room, 3);
        }

        return '';
    }

    private function findRemoteRichbotFd(string $deviceId): ?int
    {
        $deviceId = $this->tableString($deviceId);
        if ($deviceId === '') {
            return null;
        }
        foreach ($this->clientTable as $clientFd => $info) {
            if ($this->tableString($info['type'] ?? '') === 'remote_richbot'
                && $this->tableString($info['device_id'] ?? '') === $deviceId
            ) {
                return (int) $clientFd;
            }
        }

        return null;
    }

    private function handleDeviceRegister(Server $server, int $fd, array $data): void
    {
        $clientInfo = $this->clientTable->get($fd);
        if (! $clientInfo) {
            return;
        }
        $caps = $data['capabilities'] ?? $data['services'] ?? null;
        if (is_array($caps)) {
            $clientInfo['services'] = json_encode($caps);
        }
        // A device's id is fixed by the room it authenticated into; it cannot take over another device.
        if (! empty($data['device_id']) && $this->tableString($clientInfo['type'] ?? '') !== 'remote_richbot') {
            $clientInfo['device_id'] = substr($this->tableString($data['device_id']), 0, 64);
        }
        $clientInfo['last_seen'] = time();
        $this->storeClient($fd, $clientInfo);

        $deviceId = $this->tableString($clientInfo['device_id'] ?? '');
        if ($this->tableString($clientInfo['type'] ?? '') === 'remote_richbot') {
            $this->touchRemoteRichbot($deviceId, 'online', $clientInfo['user_id'] ?? null);
        }

        $server->push($fd, json_encode([
            'type' => 'device_registered',
            'device_id' => $deviceId,
            'room' => $this->tableString($clientInfo['room_id'] ?? ''),
        ]));

        $this->forwardToDashboards($server, $this->tableString($clientInfo['room_id'] ?? ''), [
            'type' => 'device_status',
            'device_id' => $deviceId,
            'status' => 'online',
            'capabilities' => is_array($caps) ? $caps : json_decode($clientInfo['services'] ?? '[]', true),
        ], $fd);
    }

    private function handleDeviceCommand(Server $server, int $fd, array $data): void
    {
        $deviceId = $this->tableString($data['device_id'] ?? '');
        if (! $this->clientMayUseDevice($fd, $deviceId)) {
            $server->push($fd, json_encode([
                'type' => 'device_command_response',
                'ok' => false,
                'error' => 'Device not allowed',
                'device_id' => $deviceId,
                'command' => $data['command'] ?? null,
            ]));
            return;
        }
        $targetFd = $this->findRemoteRichbotFd($deviceId);
        if (! $targetFd) {
            $server->push($fd, json_encode([
                'type' => 'device_command_response',
                'ok' => false,
                'error' => 'Device not connected',
                'device_id' => $deviceId,
                'command' => $data['command'] ?? null,
            ]));
            return;
        }

        $payload = $data;
        $payload['type'] = 'device_command';
        $payload['source_fd'] = $fd;
        $server->push($targetFd, json_encode($payload));
    }

    private function handleDeviceCommandResponse(Server $server, int $fd, array $data): void
    {
        $this->recordCommandResult($fd, $data);
        $sourceFd = (int) ($data['source_fd'] ?? 0);
        $payload = $data;
        $payload['type'] = 'device_command_response';
        if ($sourceFd && $this->clientTable->get($sourceFd)) {
            $server->push($sourceFd, json_encode($payload));
            return;
        }
        $clientInfo = $this->clientTable->get($fd);
        $this->forwardToDashboards($server, $this->tableString($clientInfo['room_id'] ?? ''), $payload, $fd);
    }

    private function handleDeviceMedia(Server $server, int $fd, array $data): void
    {
        $clientInfo = $this->clientTable->get($fd);
        if (! $clientInfo) {
            return;
        }
        $room = $this->tableString($clientInfo['room_id'] ?? '');
        $deviceId = $this->tableString($clientInfo['device_id'] ?? ($data['device_id'] ?? ''));
        $mediaType = $data['media_type'] ?? $data['kind'] ?? 'image';
        $payload = [
            'type' => 'device_media',
            'device_id' => $deviceId,
            'media_type' => $mediaType,
            'format' => $data['format'] ?? 'jpg',
            'data' => $data['data'] ?? $data['image'] ?? $data['payload'] ?? null,
            'sample_rate' => $data['sample_rate'] ?? null,
        ];
        $this->forwardToDashboards($server, $room, $payload, $fd);

        if (in_array($mediaType, ['image', 'screen', 'jpg', 'jpeg'], true) && ! empty($payload['data'])) {
            if ($this->tableString($clientInfo['type'] ?? '') === 'remote_richbot') {
                $this->storeLatestFrame($deviceId, (string) $payload['data']);
            }
            $this->maybeSendVisionFrame($server, $room, (string) $payload['data']);
        }
    }

    /**
     * A headless device transcribed speech itself (Whisper on the device): show it on dashboards
     * and run the device's keyword triggers, which may hand the words to its live assistant.
     */
    private function handleDeviceTranscript(Server $server, int $fd, array $data): void
    {
        $clientInfo = $this->clientTable->get($fd);
        if (! $clientInfo || $this->tableString($clientInfo['type'] ?? '') !== 'remote_richbot') {
            return;
        }
        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '') {
            return;
        }
        $room = $this->tableString($clientInfo['room_id'] ?? '');
        $deviceId = $this->tableString($clientInfo['device_id'] ?? '');
        $this->forwardToDashboards($server, $room, [
            'type' => 'transcript_complete',
            'transcript' => $text,
            'source' => 'device',
        ], $fd);

        try {
            foreach (app(RemoteRichbotKeywordService::class)->handleTranscript($deviceId, $text) as $hit) {
                $this->injectAssistantUserText($server, $room, (string) ($hit['text'] ?? $text));
            }
        } catch (\Throwable $e) {
            Log::warning('[SERVER] Device transcript keyword match failed', ['device_id' => $deviceId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Keep the newest still from each device so tools can "look" through it.
     */
    private function storeLatestFrame(string $deviceId, string $data): void
    {
        try {
            $path = \App\Services\RemoteRichbotSenses::framePath($deviceId);
            if ($path === null) {
                return;
            }
            $raw = base64_decode(preg_replace('#^data:image/[a-z]+;base64,#i', '', $data), true);
            if ($raw === false || strlen($raw) < 100 || strlen($raw) > 5 * 1024 * 1024) {
                return;
            }
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $tmp = $path.'.'.getmypid().'.tmp';
            if (file_put_contents($tmp, $raw) !== false) {
                @chmod($tmp, 0644);
                rename($tmp, $path);
            }
        } catch (\Throwable $e) {
            Log::warning('[SERVER] Failed to store device frame', ['device_id' => $deviceId, 'error' => $e->getMessage()]);
        }
    }

    private function pushQueuedDeviceCommands(Server $server): void
    {
        try {
            $fds = [];
            foreach ($this->clientTable as $clientFd => $info) {
                if ($this->tableString($info['type'] ?? '') === 'remote_richbot') {
                    $fds[$this->tableString($info['device_id'] ?? '')] = (int) $clientFd;
                }
            }
            unset($fds['']);
            if ($fds === []) {
                return;
            }
            $devices = RemoteRichbot::query()->whereIn('remote_richbot_id', array_keys($fds))->pluck('remote_richbot_id', 'id');
            if ($devices->isEmpty()) {
                return;
            }
            $commands = \App\Models\Command::query()
                ->whereIn('remote_richbot_id', $devices->keys())
                ->where('status', 'pending')
                ->where('created_at', '>=', now()->subMinutes(10))
                ->orderBy('id')
                ->get();
            foreach ($commands as $command) {
                $fd = $fds[$devices[$command->remote_richbot_id] ?? ''] ?? null;
                if (! $fd || ! $server->isEstablished($fd)) {
                    continue;
                }
                $parameters = is_array($command->parameters) ? $command->parameters : (json_decode((string) $command->parameters, true) ?: []);
                if ($command->command === 'configure') {
                    // A headless device was just claimed: its open connection now acts as the new owner.
                    $this->refreshDeviceOwner($fd, (int) $command->remote_richbot_id);
                }
                $server->push($fd, json_encode([
                    'type' => 'device_command',
                    'command' => $command->command,
                    'parameters' => $parameters,
                    'command_id' => $command->id,
                ]));
                $command->status = 'sent';
                $command->save();
            }
        } catch (\Throwable $e) {
            Log::warning('[SERVER] Failed to push device commands', ['error' => $e->getMessage()]);
        }
    }

    private function maybeSendVisionFrame(Server $server, string $room, string $data): void
    {
        if ($room === '') {
            return;
        }
        $now = microtime(true);
        if (($this->lastVisionAt[$room] ?? 0) > ($now - 2.5)) {
            return;
        }
        $this->lastVisionAt[$room] = $now;

        $imageUrl = str_starts_with($data, 'data:') ? $data : 'data:image/jpeg;base64,'.$data;
        $item = [
            'type' => 'conversation.item.create',
            'item' => [
                'type' => 'message',
                'role' => 'user',
                'content' => [
                    [
                        'type' => 'input_image',
                        'image_url' => $imageUrl,
                    ],
                ],
            ],
        ];
        foreach ($this->clientTable as $clientFd => $info) {
            if ($this->tableString($info['type'] ?? '') === 'openai'
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                $server->push($clientFd, json_encode($item));
            }
        }
    }

    private function handleAttachAssistant(Server $server, int $fd, array $data): void
    {
        $clientInfo = $this->clientTable->get($fd);
        if (! $clientInfo) {
            return;
        }
        $room = $this->tableString($clientInfo['room_id'] ?? '');
        if ($room === '') {
            $deviceId = $this->tableString($data['device_id'] ?? $clientInfo['device_id'] ?? '');
            $room = $deviceId !== '' ? 'remote-'.$deviceId : '';
        }
        if ($room === '') {
            $server->push($fd, json_encode(['type' => 'error', 'message' => 'No room for assistant']));
            return;
        }

        $assistantId = $data['assistant_id'] ?? null;
        $deviceId = $this->tableString($data['device_id'] ?? $clientInfo['device_id'] ?? '');
        if (str_starts_with($deviceId, 'mgr_')) {
            $deviceId = substr($deviceId, 4);
        }
        if ($this->tableString($clientInfo['type'] ?? '') === 'dashboard' && ! empty($data['device_id'])) {
            $deviceId = $this->tableString($data['device_id']);
        }

        $user = null;
        if (! empty($clientInfo['user_id'])) {
            $user = User::find($clientInfo['user_id']);
        }

        if (! $user || ($deviceId !== '' && ! $this->clientMayUseDevice($fd, $deviceId))) {
            $server->push($fd, json_encode(['type' => 'error', 'message' => 'Device not allowed']));
            return;
        }
        if ($assistantId && ! app(RemoteRichbotAccess::class)->mayStartAssistant($user, $assistantId)) {
            $server->push($fd, json_encode(['type' => 'error', 'message' => 'You are not allowed to use this assistant.']));
            return;
        }

        if (! $assistantId) {
            foreach ($this->clientTable as $clientFd => $info) {
                if ($this->tableString($info['type'] ?? '') === 'openai'
                    && $this->tableString($info['room_id'] ?? '') === $room
                ) {
                    $server->close($clientFd);
                }
            }
            $this->persistDeviceAssistant($deviceId, null);
            $server->push($fd, json_encode(['type' => 'assistant_detached', 'device_id' => $deviceId]));
            return;
        }

        $replace = ! empty($data['replace']);
        if ($this->roomHasType($room, 'openai') && ! $replace) {
            $this->persistDeviceAssistant($deviceId, $assistantId);
            $server->push($fd, json_encode([
                'type' => 'assistant_attached',
                'assistant_id' => $assistantId,
                'device_id' => $deviceId,
                'room' => $room,
            ]));
            return;
        }

        if ($this->roomHasType($room, 'openai')) {
            foreach ($this->clientTable as $clientFd => $info) {
                if ($this->tableString($info['type'] ?? '') === 'openai'
                    && $this->tableString($info['room_id'] ?? '') === $room
                ) {
                    $server->close($clientFd);
                }
            }
        }

        $this->addAssistantToRoom($server, $fd, $assistantId, $room, $user, 'pcm16');

        $this->persistDeviceAssistant($deviceId, $assistantId);
        $clientInfo['assistant_id'] = substr((string) $assistantId, 0, 64);
        $this->storeClient($fd, $clientInfo);

        $server->push($fd, json_encode([
            'type' => 'assistant_attached',
            'assistant_id' => $assistantId,
            'device_id' => $deviceId,
            'room' => $room,
        ]));
    }

    /**
     * The signed-in user on this connection may use the device (owner or device admin).
     */
    private function refreshDeviceOwner(int $fd, int $deviceRowId): void
    {
        $clientInfo = $this->clientTable->get($fd);
        $device = RemoteRichbot::query()->find($deviceRowId);
        if (! $clientInfo || ! $device) {
            return;
        }
        $clientInfo['user_id'] = (int) $device->user_id;
        $this->storeClient($fd, $clientInfo);
    }

    /**
     * A device answering a queued command (it carries command_id) marks that command done or failed.
     */
    private function recordCommandResult(int $fd, array $data): void
    {
        $commandId = (int) ($data['command_id'] ?? 0);
        $clientInfo = $this->clientTable->get($fd);
        if ($commandId <= 0 || ! $clientInfo || $this->tableString($clientInfo['type'] ?? '') !== 'remote_richbot') {
            return;
        }
        try {
            $device = RemoteRichbot::query()->where('remote_richbot_id', $this->tableString($clientInfo['device_id'] ?? ''))->first();
            if (! $device) {
                return;
            }
            \App\Models\Command::query()
                ->where('id', $commandId)
                ->where('remote_richbot_id', $device->id)
                ->whereIn('status', ['pending', 'sent', 'in_progress'])
                ->update(['status' => ($data['ok'] ?? true) ? 'completed' : 'failed']);
        } catch (\Throwable $e) {
            Log::warning('[SERVER] Failed to record command result', ['command_id' => $commandId, 'error' => $e->getMessage()]);
        }
    }

    private function clientMayUseDevice(int $fd, string $deviceId): bool
    {
        $clientInfo = $this->clientTable->get($fd);
        $userId = (int) ($clientInfo['user_id'] ?? 0);
        if ($deviceId === '' || $userId <= 0) {
            return false;
        }
        $access = app(RemoteRichbotAccess::class);

        return $access->canUse(User::find($userId), $access->findByDeviceId($deviceId));
    }

    private function persistDeviceAssistant(string $deviceId, $assistantId): void
    {
        if ($deviceId === '' || str_starts_with($deviceId, 'mgr_')) {
            return;
        }
        try {
            $row = RemoteRichbot::where('remote_richbot_id', $deviceId)->first();
            if (! $row) {
                return;
            }
            $row->assistant_id = $assistantId ?: null;
            $row->save();
        } catch (\Throwable $e) {
            Log::warning('[SERVER] Failed to persist device assistant', [
                'device_id' => $deviceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function forwardToDashboards(Server $server, string $room, array $payload, $exceptFd = null): void
    {
        if ($room === '') {
            return;
        }
        foreach ($this->clientTable as $clientFd => $info) {
            if ($exceptFd !== null && (int) $clientFd === (int) $exceptFd) {
                continue;
            }
            if ($this->tableString($info['type'] ?? '') === 'dashboard'
                && $this->tableString($info['room_id'] ?? '') === $room
            ) {
                $server->push($clientFd, json_encode($payload));
            }
        }
    }
} 