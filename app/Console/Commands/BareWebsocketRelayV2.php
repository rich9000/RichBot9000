<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use React\EventLoop\Factory;
use Ratchet\Client\Connector;
use React\Socket\Connector as ReactConnector;
use Illuminate\Support\Facades\Log;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Tool;
use App\Models\User;
use App\Services\OrchestratorService;
use App\Services\Tools\ToolDispatcher;
use App\Services\TokenBudget;
use App\Services\UsageContext;
use App\Services\UsageRecorder;

class BareWebsocketRelayV2 extends Command
{
    protected $signature = 'bare:assistant-v2 {room} {assistant_id} {--conversation_id=} {--debug} {--user_id=} {--richbot_token=} {--second-delay=} {--audio-output-pcm16}';
    protected $description = 'Start a modular WebSocket relay (V2) between OpenAI and the bare WebSocket server';

    private $room;
    private $assistant;
    private $conversation;
    private $user;
    private $isDebug = false;
    private $secondDelay = 0;
    private $richbotToken;
    private $userId;
    private $openaiConn;
    private $bareConn;
    private $messageCount = 0;
    private $openaiMessageCount = 0;
    private $bareMessageCount = 0;
    private $lastMessageTime;

    private $conversation_id;
    private $loop;
    private $twilioReady = false;
    private $openaiReady = false;
    private $greetingSent = false;
    private $sessionConfigured = false;
    private $inactivityTimerStarted = false;
    private $openaiReconnects = 0;
    private $realtimeModels = ['gpt-realtime-2.1', 'gpt-realtime', 'gpt-4o-mini-realtime-preview'];
    private $realtimeModelIndex = 0;
    private array $handledFunctionCalls = [];
    private bool $assistantSpeaking = false;
    // When the audio already sent should finish playing on the call (microtime).
    private float $playbackEndsAt = 0.0;
    private bool $responseActive = false;
    private bool $endCallPending = false;
    private bool $usePcm16 = false;
    private array $persistedTranscripts = [];

    public function handle()
    {
        $this->initializeParameters();
        $this->validateAndLoadData();
        $this->displayStartupInfo();

        $this->loop = Factory::create();
        
        // Connect to Bare WebSocket Server
        $bareUrl = "wss://".config('app.domain').":".config('app.ws_port_alt')."/openai/{$this->room}/{$this->assistant->id}";
        $this->connectToBareServer($this->loop, $bareUrl);
        
        // Connect to OpenAI
        $this->connectToOpenAI($this->loop);
        
        $this->loop->run();
    }

    private function initializeParameters()
    {
        $this->room = $this->argument('room');
        $assistantId = $this->argument('assistant_id');
        $this->conversation_id = $this->option('conversation_id');
        $this->isDebug = $this->option('debug');
        $this->userId = $this->option('user_id');
        $this->richbotToken = $this->option('richbot_token');
        $this->secondDelay = $this->option('second-delay') ?? 0;
        $this->usePcm16 = (bool) $this->option('audio-output-pcm16');
        if ($this->usePcm16) {
            $this->twilioReady = true;
        }

        if ($this->secondDelay > 0) {
            $this->info("Second Delay: {$this->secondDelay}");
            sleep($this->secondDelay);
        }
    }

    private function validateAndLoadData()
    {
        $assistantId = $this->argument('assistant_id');
        $this->assistant = Assistant::with(['tools.toolParameters'])->find($assistantId);

        if (!$this->assistant) {
            $this->error("Assistant not found: {$assistantId}");
            Log::error("[OPENAI RELAY V2] Assistant not found", ['assistant_id' => $assistantId]);
            return;
        }

        if ($this->conversation_id) {
            $this->conversation = Conversation::find($this->conversation_id);
        } else {
            $this->conversation = Conversation::create([
                'room' => $this->room,
                'assistant_id' => $assistantId,
                'assistant_type' => 'assistant',
            ]);
        }

        if ($this->userId) {
            $this->user = User::find($this->userId);
        }
        if (!$this->user && $this->conversation?->user_id) {
            $this->user = User::find($this->conversation->user_id);
        }
        if (!$this->user && $this->conversation?->conversation_path_id) {
            $pathUserId = $this->conversation->conversationPath?->user_id;
            if ($pathUserId) {
                $this->user = User::find($pathUserId);
            }
        }
        if (!$this->user && $this->assistant?->user_id) {
            $this->user = User::find($this->assistant->user_id);
        }
    }

    private function realtimeUserId(): ?int
    {
        if ($this->user?->id) {
            return (int) $this->user->id;
        }

        return $this->conversation?->user_id ? (int) $this->conversation->user_id : null;
    }

    private function allowRealtimeSpend(): bool
    {
        return TokenBudget::allowSpend($this->realtimeUserId());
    }

    private function sendTokenBudgetExceeded(): void
    {
        $payload = json_encode([
            'type' => 'error',
            'event' => 'error',
            'code' => 'token_budget_exceeded',
            'error' => 'AI is paused. Buy a pack or ask an admin for a grant.',
        ]);
        if ($this->bareConn) {
            try {
                $this->bareConn->send($payload);
            } catch (\Throwable $e) {
                Log::warning('[OPENAI RELAY V2] Failed to send token budget error', [
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function displayStartupInfo()
    {
        $this->info("Starting Bare WebSocket Relay V2");
        $this->info("===========================");
        $this->info("Room: {$this->room}");
        $this->info("Assistant ID: {$this->assistant->id}");
        $this->info("Assistant: {$this->assistant->name}");
        $this->info("Model: {$this->assistant->model}");
        $this->info("Debug Mode: " . ($this->isDebug ? 'ON' : 'OFF'));

        if ($this->user) {
            $this->info("User: {$this->user->name}");
        }

        if ($this->richbotToken) {
            $this->info("Richbot Token: {$this->richbotToken}");
        }

        Log::info("[OPENAI RELAY V2] Starting connection", [
            'room' => $this->room,
            'assistant_id' => $this->assistant->id,
            'assistant_name' => $this->assistant->name,
            'debug_mode' => $this->isDebug,
            'user_id' => $this->userId,
            'has_richbot_token' => !empty($this->richbotToken)
        ]);
    }

    private function registerHandlers(ConversationOrchestrator $orchestrator)
    {
        $orchestrator->registerHandler('join', function ($data) {
            $this->info("Joined room: " . ($data['room'] ?? 'unknown'));
            Log::info("[OPENAI RELAY V2] Joined room", ['room' => $data['room'] ?? 'unknown']);
        });

        $orchestrator->registerHandler('message', function ($data) {
            $this->info("Received message: " . json_encode($data));
            Log::info("[OPENAI RELAY V2] Received message", ['data' => $data]);
        });

        $orchestrator->registerHandler('error', function ($data) {
            $this->error("Error: " . json_encode($data));
            Log::error("[OPENAI RELAY V2] Error", ['data' => $data]);
        });

        // Add more handlers as needed for specific message types
        $orchestrator->registerHandler('heartbeat', function ($data) {
            if ($this->isDebug) {
                $this->info("Heartbeat received");
            }
        });
    }

    private function connectToBareServer($loop, $bareUrl)
    {
        $connector = new Connector($loop, new ReactConnector($loop, [
            'tls' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ]));

        $connector($bareUrl)->then(function($conn) use ($loop) {
            Log::info("[OPENAI RELAY V2] Connected to Bare WebSocket", [
                'room' => $this->room,
                'assistant' => $this->assistant->id
            ]);

            $this->bareConn = $conn;
            
            // Join the specified room
            $this->bareConn->send(json_encode([
                'type' => 'join',
                'room' => $this->room
            ]));
            
            // Handle messages from Bare WebSocket Server
            $this->bareConn->on('message', function($msg) {
                $this->handleBareMessage($msg);
            });

            // Handle connection closure
            $this->bareConn->on('close', function() use ($loop) {
                Log::error("[OPENAI RELAY V2] Bare WebSocket connection closed");
                $loop->stop();
            });

        }, function($e) use ($loop) {
            Log::error("[OPENAI RELAY V2] Could not connect to Bare WebSocket", [
                'error' => $e->getMessage()
            ]);
            $loop->stop();
        });
    }

    private function connectToOpenAI($loop)
    {
        if (! $this->allowRealtimeSpend()) {
            Log::warning('[OPENAI RELAY V2] Token budget depleted, skipping OpenAI', [
                'room' => $this->room,
                'user_id' => $this->realtimeUserId(),
            ]);
            $this->sendTokenBudgetExceeded();

            return;
        }

        $connector = new Connector($loop, new ReactConnector($loop, [
            'tls' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ]));

        $model = $this->currentRealtimeModel();
        $openaiUrl = "wss://api.openai.com/v1/realtime?model={$model}";
        $openaiHeaders = [
            'Authorization' => 'Bearer ' . config('services.openai.api_key'),
        ];
        if (str_contains($model, 'preview')) {
            $openaiHeaders['OpenAI-Beta'] = 'realtime=v1';
        }

        Log::info("[OPENAI RELAY V2] Connecting to OpenAI", [
            'room' => $this->room,
            'model' => $model,
        ]);

        $connector($openaiUrl, [], $openaiHeaders)->then(function($conn) use ($loop) {
            Log::info("[OPENAI RELAY V2] Connected to OpenAI", [
                'room' => $this->room
            ]);

            $this->openaiConn = $conn;
            $this->openaiReady = false;
            $this->sessionConfigured = false;
            $this->lastMessageTime = time();

            if (!$this->inactivityTimerStarted) {
                $this->inactivityTimerStarted = true;
                $loop->addPeriodicTimer(2, function() {
                    if (!$this->openaiConn || !$this->openaiReady) {
                        return;
                    }
                    $timeSinceLastMessage = time() - $this->lastMessageTime;
                    if ($timeSinceLastMessage >= 60) {
                        if (! $this->allowRealtimeSpend()) {
                            $this->sendTokenBudgetExceeded();
                            return;
                        }
                        try {
                            $this->openaiConn->send(json_encode([
                                'type' => 'response.create',
                                'response' => ['output_modalities' => ['audio']],
                            ]));
                        } catch (\Exception $e) {
                            Log::error("[OPENAI RELAY V2] Failed to send inactivity response.create", [
                                'error' => $e->getMessage()
                            ]);
                        }
                        $this->lastMessageTime = time();
                    }
                });
            }

            $this->openaiConn->on('message', function($msg) {
                $this->handleOpenAIMessage($msg);
            });

            $this->openaiConn->on('close', function() use ($loop) {
                Log::error("[OPENAI RELAY V2] OpenAI connection closed", ['room' => $this->room]);
                $this->openaiConn = null;
                $this->openaiReady = false;
                $this->sessionConfigured = false;
                $this->scheduleOpenAIReconnect($loop);
            });

        }, function($e) use ($loop) {
            Log::error("[OPENAI RELAY V2] Could not connect to OpenAI", [
                'error' => $e->getMessage(),
                'room' => $this->room,
            ]);
            $this->scheduleOpenAIReconnect($loop);
        });
    }

    private function scheduleOpenAIReconnect($loop)
    {
        if ($this->realtimeModelIndex < count($this->realtimeModels) - 1) {
            $this->realtimeModelIndex++;
            Log::info("[OPENAI RELAY V2] Trying next OpenAI model", [
                'model' => $this->realtimeModels[$this->realtimeModelIndex],
                'room' => $this->room,
            ]);
            $loop->addTimer(1, function() use ($loop) {
                $this->connectToOpenAI($loop);
            });
            return;
        }

        if ($this->openaiReconnects >= 4) {
            Log::error("[OPENAI RELAY V2] Giving up OpenAI reconnects", ['room' => $this->room]);
            return;
        }
        $this->openaiReconnects++;
        $delay = min(8, $this->openaiReconnects * 2);
        Log::info("[OPENAI RELAY V2] Reconnecting to OpenAI", [
            'attempt' => $this->openaiReconnects,
            'delay' => $delay,
            'room' => $this->room,
        ]);
        $loop->addTimer($delay, function() use ($loop) {
            $this->connectToOpenAI($loop);
        });
    }

    private function currentRealtimeModel(): string
    {
        return $this->realtimeModels[$this->realtimeModelIndex] ?? 'gpt-realtime-2.1';
    }

    private function configureOpenAISession()
    {
        if (!$this->openaiConn) {
            return;
        }

        try {
            $turnDetection = [
                'type' => 'server_vad',
                'threshold' => 0.4,
                'prefix_padding_ms' => 200,
                'silence_duration_ms' => 400,
                'create_response' => true,
                'interrupt_response' => true,
            ];
            $tools = $this->realtimeTools();
            $model = $this->currentRealtimeModel();
            $pcm = $this->usePcm16;

            if (str_contains($model, 'preview')) {
                $sessionConfig = [
                    'type' => 'session.update',
                    'event_id' => uniqid('evt_'),
                    'session' => [
                        'instructions' => $this->getInstructions(),
                        'input_audio_format' => $pcm ? 'pcm16' : 'g711_ulaw',
                        'output_audio_format' => $pcm ? 'pcm16' : 'g711_ulaw',
                        'input_audio_transcription' => [
                            'model' => 'whisper-1',
                        ],
                        'voice' => 'alloy',
                        'modalities' => ['audio', 'text'],
                        'tools' => $tools,
                        'tool_choice' => 'auto',
                        'turn_detection' => $turnDetection,
                    ],
                ];
            } else {
                $inputFormat = $pcm
                    ? ['type' => 'audio/pcm', 'rate' => 24000]
                    : ['type' => 'audio/pcmu'];
                $outputFormat = $pcm
                    ? ['type' => 'audio/pcm', 'rate' => 24000]
                    : ['type' => 'audio/pcmu'];
                $sessionConfig = [
                    'type' => 'session.update',
                    'event_id' => uniqid('evt_'),
                    'session' => [
                        'type' => 'realtime',
                        'model' => $model,
                        'output_modalities' => ['audio'],
                        'instructions' => $this->getInstructions(),
                        'tools' => $tools,
                        'tool_choice' => 'auto',
                        'audio' => [
                            'input' => [
                                'format' => $inputFormat,
                                'turn_detection' => $turnDetection,
                                'transcription' => [
                                    'model' => 'whisper-1',
                                ],
                            ],
                            'output' => [
                                'format' => $outputFormat,
                                'voice' => 'alloy',
                            ],
                        ],
                    ],
                ];
            }

            $this->openaiConn->send(json_encode($sessionConfig));
            Log::info("[OPENAI RELAY V2] Session configured", [
                'room' => $this->room,
                'assistant_id' => $this->assistant->id,
                'model' => $model,
                'audio_format' => $pcm ? 'pcm16' : 'g711_ulaw',
                'tool_count' => count($tools),
                'tools' => array_column($tools, 'name'),
            ]);
        } catch (\Exception $e) {
            Log::error("[OPENAI RELAY V2] Failed to configure OpenAI session", [
                'error' => $e->getMessage(),
                'room' => $this->room
            ]);
        }
    }

    private function getInstructions(): string
    {
        $parts = [];
        if (!empty($this->assistant->system_message)) {
            $parts[] = $this->assistant->system_message;
        }
        if ($this->conversation) {
            if (!empty($this->conversation->system_message)) {
                $parts[] = $this->conversation->system_message;
            }
            if (!empty($this->conversation->prompt)) {
                $parts[] = 'Call prompt: '.$this->conversation->prompt;
            }
            $startPrompt = $this->conversation->path_state['start_call']['prompt'] ?? null;
            if (!empty($startPrompt) && $startPrompt !== ($this->conversation->prompt ?? null)) {
                $parts[] = 'Call prompt: '.$startPrompt;
            }
        }
        $skillIndex = app(\App\Services\AssistantSkills::class)->indexText($this->assistant);
        if ($skillIndex !== '') {
            $parts[] = $skillIndex;
        }
        $toolNames = array_column($this->realtimeTools(), 'name');
        if ($toolNames) {
            $parts[] = 'Available tools: '.implode(', ', $toolNames).'. Use these tools when the user asks. Do not say the tools are unavailable.';
        }
        $surveyBrief = $this->surveyCallBriefing();
        if ($surveyBrief) {
            $parts[] = $surveyBrief;
        }
        $thread = $this->threadBriefing();
        if ($thread) {
            $parts[] = $thread;
        }
        if ($this->usePcm16) {
            $parts[] = 'You are on a live voice call in the chat app, continuing this same thread. Do not give a long greeting if recent messages already exist. Speak clearly and briefly. If the user starts talking, stop and listen.';
        } else {
            $parts[] = 'You are on a live phone call. Speak clearly and briefly. Greet the person when the call starts. If the user starts talking, stop and listen.';
        }
        return implode("\n\n", $parts);
    }

    private function threadBriefing(): ?string
    {
        if (!$this->conversation) {
            return null;
        }

        $rows = $this->conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->orderByDesc('created_at')
            ->limit(16)
            ->get();

        $picked = [];
        $total = 0;
        foreach ($rows as $row) {
            $text = $this->plainMessageText((string) $row->content);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > 360) {
                $text = mb_substr($text, 0, 360).'…';
            }
            $line = strtoupper((string) $row->role).': '.$text;
            $total += mb_strlen($line);
            if ($total > 2400) {
                break;
            }
            $picked[] = $line;
        }
        if (!$picked) {
            return null;
        }

        return "This voice session continues the same chat thread. Recent messages:\n".implode("\n", array_reverse($picked));
    }

    private function plainMessageText(string $content): string
    {
        $raw = trim($content);
        if ($raw !== '' && str_starts_with($raw, '{')) {
            $parsed = json_decode($raw, true);
            if (is_array($parsed) && ($parsed['source'] ?? '') === 'voice' && is_string($parsed['text'] ?? null)) {
                return trim($parsed['text']);
            }
        }

        return $raw;
    }

    private function surveyCallBriefing(): ?string
    {
        $state = $this->conversation?->path_state;
        if (!is_array($state) || empty($state['survey_id'])) {
            return null;
        }

        $contact = $state['contact'] ?? [];
        if (is_object($contact)) {
            $contact = [
                'name' => $contact->name ?? null,
                'phone' => $contact->phone ?? null,
            ];
        }
        $name = $contact['name'] ?? 'the person you called';
        $phone = $contact['phone'] ?? null;
        $title = $state['survey_title'] ?? 'this survey';
        $style = $state['style'] ?? 'casual';
        $lines = [
            "Survey: {$title}.",
            $style === 'formal'
                ? 'Style: formal. Say this is a short survey and ask each question as written, offering the choices.'
                : 'Style: casual. Keep it a natural conversation: never say survey or questionnaire, ask questions in your own words, react to answers, and match what they say to the choices yourself instead of reading options aloud.',
            'Use survey_question_next, survey_answer_submit, and survey_complete with these ids: '
                .'campaign_id='.($state['campaign_id'] ?? 'unknown')
                .', contact_id='.($state['contact_id'] ?? 'unknown')
                .', campaign_contact_id='.($state['campaign_contact_id'] ?? 'unknown')
                .', response_id='.($state['response_id'] ?? 'unknown')
                .', survey_id='.($state['survey_id'] ?? 'unknown').'.',
        ];
        if (!empty($state['outbound'])) {
            $who = $phone ? "{$name} ({$phone})" : $name;
            $lines[] = "This is an outbound call. You called {$who}. Briefly confirm you have the right person (for example: \"Hi, is this {$name}?\"). If they say yes, start talking, or just answer, continue the survey. If they say it is the wrong person, apologize and end the call. Do not interrogate, do not ask them to prove who they are, and do not stall on verification.";
        }
        $extra = trim((string) ($state['call_prompt'] ?? ''));
        if ($extra !== '') {
            $lines[] = $extra;
        }
        $lines[] = 'If survey_question_next returns interview.mode discussion, keep discussing until they confirm the topic was fully covered. If mode is repeatable, loop until they say that is all, then submit once. survey_question_next already skips follow-ups that do not apply.';

        return implode(' ', $lines);
    }

    private function handleBareMessage($msg)
    {
        try {
            $message = json_decode($msg, true);
            if (!is_array($message)) {
                return;
            }

            $this->bareMessageCount++;
            $this->lastMessageTime = time();
            $type = $message['type'] ?? $message['event'] ?? '';

            if ($type === 'twilio_stream_started') {
                $this->onTwilioReady();
                return;
            }

            if (in_array($type, ['joined', 'user_joined', 'connected', 'start', 'stop', 'mark', 'dtmf'], true)) {
                return;
            }

            if ($this->bareMessageCount % 10 === 1) {
                Log::info("[OPENAI RELAY V2] Received Bare message", [
                    'type' => $type ?: 'unknown',
                    'room' => $this->room,
                    'count' => $this->bareMessageCount
                ]);
            }

            if ($type === 'input_audio_buffer.append') {
                $audio = $message['audio'] ?? ($message['media']['payload'] ?? null);
                if ($audio && $this->openaiConn) {
                    $this->openaiConn->send(json_encode([
                        'type' => 'input_audio_buffer.append',
                        'audio' => $audio,
                    ]));
                }
                return;
            }

            $forwardToOpenAI = in_array($type, [
                'input_audio_buffer.commit',
                'input_audio_buffer.clear',
                'conversation.item.create',
                'response.create',
                'session.update',
            ], true);

            if ($forwardToOpenAI && $this->openaiConn) {
                $this->openaiConn->send($msg);
            }
        } catch (\Exception $e) {
            Log::error("[OPENAI RELAY V2] Error processing Bare message", [
                'error' => $e->getMessage(),
                'room' => $this->room
            ]);
        }
    }

    private function onTwilioReady()
    {
        if ($this->twilioReady) {
            return;
        }

        $this->twilioReady = true;
        Log::info("[OPENAI RELAY V2] Twilio stream is ready", ['room' => $this->room]);

        if ($this->loop) {
            $this->loop->addTimer(0.4, function () {
                $this->sendGreetingIfReady();
            });
            return;
        }

        $this->sendGreetingIfReady();
    }

    private function sendGreetingIfReady()
    {
        if ($this->greetingSent || !$this->twilioReady || !$this->openaiReady || !$this->openaiConn) {
            return;
        }
        if (! $this->allowRealtimeSpend()) {
            $this->sendTokenBudgetExceeded();
            return;
        }

        $this->greetingSent = true;
        $this->openaiConn->send(json_encode([
            'type' => 'response.create',
            'event_id' => uniqid('evt_'),
            'response' => [
                'output_modalities' => ['audio'],
            ],
        ]));
        Log::info("[OPENAI RELAY V2] Initial greeting sent after Twilio stream start", [
            'room' => $this->room
        ]);
    }

    private function handleOpenAIMessage($msg)
    {
        try {
            $message = json_decode($msg, true);
            if (!is_array($message)) {
                return;
            }

            $this->openaiMessageCount++;
            $this->lastMessageTime = time();
            $type = $message['type'] ?? 'unknown';

            if ($type === 'error') {
                // A barge-in cancel when nothing is playing is expected and harmless.
                $level = ($message['error']['code'] ?? null) === 'response_cancel_not_active' ? 'debug' : 'error';
                Log::log($level, "[OPENAI RELAY V2] OpenAI error", [
                    'room' => $this->room,
                    'error' => $message['error'] ?? $message,
                ]);
            } elseif ($type === 'session.created' && !$this->sessionConfigured) {
                $this->sessionConfigured = true;
                $this->configureOpenAISession();
            } elseif ($type === 'session.updated') {
                $this->openaiReady = true;
                $this->openaiReconnects = 0;
                Log::info("[OPENAI RELAY V2] OpenAI session ready", [
                    'room' => $this->room,
                    'tool_names' => array_column($message['session']['tools'] ?? [], 'name'),
                ]);
                $this->sendGreetingIfReady();
            } elseif ($type === 'input_audio_buffer.speech_started') {
                $this->handleUserInterrupt();
            } elseif (in_array($type, [
                'conversation.item.input_audio_transcription.completed',
                'response.audio_transcript.done',
                'response.output_audio_transcript.done',
            ], true)) {
                try {
                    $role = str_starts_with($type, 'conversation.item.input') ? 'user' : 'assistant';
                    $this->persistVoiceTranscript($role, $this->transcriptFromEvent($message));
                } catch (\Throwable $e) {
                    Log::warning('[OPENAI RELAY V2] Failed to persist transcript', [
                        'room' => $this->room,
                        'type' => $type,
                        'error' => $e->getMessage(),
                    ]);
                }
            } elseif ($type === 'response.created') {
                $this->responseActive = true;
            } elseif (in_array($type, ['response.output_audio.delta', 'response.audio.delta'], true)) {
                $this->assistantSpeaking = true;
                $this->trackPlayback((string) ($message['delta'] ?? ''));
            } elseif (in_array($type, ['response.done', 'response.cancelled', 'response.output_audio.done', 'response.audio.done'], true)) {
                $this->assistantSpeaking = false;
                if ($type === 'response.done' || $type === 'response.cancelled') {
                    $this->responseActive = false;
                }
                if ($type === 'response.done') {
                    UsageContext::using(
                        $this->user?->id ? (int) $this->user->id : null,
                        $this->conversation?->id,
                        function () use ($message) {
                            if ($this->assistant?->id) {
                                UsageContext::setAssistant((int) $this->assistant->id);
                            }
                            UsageRecorder::recordRealtime(
                                $message['response']['usage'] ?? null,
                                $this->currentRealtimeModel(),
                                'BareWebsocketRelayV2::response.done'
                            );
                        }
                    );
                    if (! $this->allowRealtimeSpend()) {
                        $this->sendTokenBudgetExceeded();
                    }
                }
            } elseif ($type === 'response.output_item.done' || $type === 'conversation.item.done') {
                $this->maybeHandleFunctionCall($message['item'] ?? []);
            } elseif ($type === 'response.function_call_arguments.done') {
                $this->maybeHandleFunctionCall([
                    'type' => 'function_call',
                    'call_id' => $message['call_id'] ?? null,
                    'name' => $message['name'] ?? null,
                    'arguments' => $message['arguments'] ?? [],
                ]);
            } elseif (!in_array($type, ['response.output_audio_transcript.delta'], true)
                && ($this->openaiMessageCount % 10 === 1 || $this->isDebug)
            ) {
                Log::info("[OPENAI RELAY V2] Received OpenAI message", [
                    'type' => $type,
                    'room' => $this->room,
                    'count' => $this->openaiMessageCount
                ]);
            }

            if ($this->bareConn) {
                $this->bareConn->send($msg);
            }
        } catch (\Exception $e) {
            Log::error("[OPENAI RELAY V2] Error processing OpenAI message", [
                'error' => $e->getMessage(),
                'room' => $this->room
            ]);
        }
    }

    private function handleUserInterrupt(): void
    {
        Log::info("[OPENAI RELAY V2] User started speaking, interrupting playback", [
            'room' => $this->room,
            'assistant_speaking' => $this->assistantSpeaking,
        ]);

        if ($this->bareConn) {
            $this->bareConn->send(json_encode([
                'event' => 'clear',
                'streamSid' => false,
            ]));
        }

        if ($this->openaiConn) {
            $this->openaiConn->send(json_encode(['type' => 'response.cancel']));
        }

        $this->assistantSpeaking = false;
        // The clear event drops audio Twilio had not played yet.
        $this->playbackEndsAt = microtime(true);
    }

    /**
     * Twilio plays audio in real time but receives it faster, so remember when it runs out.
     */
    private function trackPlayback(string $base64): void
    {
        if ($base64 === '') {
            return;
        }
        $bytes = intdiv(strlen($base64) * 3, 4);
        $bytesPerSecond = $this->usePcm16 ? 48000 : 8000;
        $this->playbackEndsAt = max(microtime(true), $this->playbackEndsAt) + $bytes / $bytesPerSecond;
    }

    /**
     * Hang up after the current response finishes and its audio has played,
     * so the goodbye is not cut off. Capped so a call never stays open.
     */
    private function requestEndCall(): void
    {
        if ($this->endCallPending) {
            return;
        }
        $this->endCallPending = true;
        if (! $this->loop) {
            $this->sendEndCall();

            return;
        }

        $started = microtime(true);
        $this->loop->addPeriodicTimer(0.25, function ($timer) use ($started) {
            $now = microtime(true);
            $drained = ! $this->responseActive && $now >= $this->playbackEndsAt + 0.7;
            if ($drained || $now - $started > 20) {
                $this->loop->cancelTimer($timer);
                Log::info('[OPENAI RELAY V2] Ending call after playback', [
                    'room' => $this->room,
                    'waited_seconds' => round($now - $started, 2),
                    'timed_out' => ! $drained,
                ]);
                $this->sendEndCall();
            }
        });
    }

    private function maybeHandleFunctionCall(array $item): void
    {
        if (($item['type'] ?? '') !== 'function_call') {
            return;
        }

        $callId = (string) ($item['call_id'] ?? '');
        if ($callId !== '' && isset($this->handledFunctionCalls[$callId])) {
            return;
        }
        if ($callId !== '') {
            $this->handledFunctionCalls[$callId] = true;
        }

        $data = $this->handleFunction($item);
        $this->maybeFollowOrchestratorRoute($item['name'] ?? null, $data);
        $this->maybeEnterAdminMode($item['name'] ?? null, $data);
        $this->maybeSwitchAssistantOnSuccess($item['name'] ?? null, $data);

        // Hanging up: do not ask for another response, let the goodbye finish.
        if ($this->endCallPending) {
            return;
        }

        if ($this->openaiConn) {
            if (! $this->allowRealtimeSpend()) {
                $this->sendTokenBudgetExceeded();
                return;
            }
            $this->openaiConn->send(json_encode(['type' => 'response.create']));
        }
    }

    private function handleFunction(array $data)
    {
        $callId = $data['call_id'] ?? null;
        $methodName = $data['name'] ?? null;
        $methodArgs = $data['arguments'] ?? [];

        if (is_string($methodArgs)) {
            $methodArgs = json_decode($methodArgs, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $methodArgs = [];
            }
        }
        if (!is_array($methodArgs)) {
            $methodArgs = [];
        }

        Log::info("[OPENAI RELAY V2] Function call", [
            'room' => $this->room,
            'call_id' => $callId,
            'name' => $methodName,
            'arguments' => $methodArgs,
        ]);

        $result = null;
        try {
            if (app(\App\Services\AssistantSkills::class)->isTool($methodName)) {
                $result = app(\App\Services\AssistantSkills::class)->open($this->assistant, $methodArgs['skill_id'] ?? null);
            } elseif ($methodName === 'end_call' || $methodName === 'end_websocket_connection') {
                $this->requestEndCall();
                $result = ['status' => 'success', 'message' => 'Call will end after you finish speaking.'];
            } elseif ($methodName && method_exists($this, $methodName)) {
                $result = call_user_func([$this, $methodName], $methodArgs);
            } elseif ($methodName) {
                $result = app(ToolDispatcher::class)->execute(
                    $methodName,
                    $this->user,
                    $methodArgs,
                    $this->assistant,
                    $this->conversation,
                    $this
                );
            } else {
                $result = ['error' => 'Missing tool name'];
            }
        } catch (\Exception $e) {
            Log::error("[OPENAI RELAY V2] Function execution failed", [
                'room' => $this->room,
                'method' => $methodName,
                'error' => $e->getMessage(),
            ]);
            $result = ['error' => $e->getMessage()];
        }

        if ($this->openaiConn && $callId) {
            $this->openaiConn->send(json_encode([
                'type' => 'conversation.item.create',
                'item' => [
                    'type' => 'function_call_output',
                    'call_id' => $callId,
                    'output' => json_encode($result),
                ],
            ]));
            $playbookUpdate = app(\App\Services\PlaybookVoiceSession::class)->sessionUpdate($this->conversation, $methodName);
            if ($playbookUpdate) {
                $this->openaiConn->send(json_encode($playbookUpdate));
            }
        }

        if ($this->conversation) {
            try {
                $this->conversation->addMessage('tool', json_encode([
                    'name' => $methodName,
                    'arguments' => $methodArgs,
                    'result' => $result,
                    'source' => 'voice',
                ]));
            } catch (\Throwable $e) {
                Log::warning('[OPENAI RELAY V2] Failed to persist tool message', [
                    'room' => $this->room,
                    'name' => $methodName,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    private function realtimeTools(): array
    {
        $tools = $this->assistant?->getRealtimeAssistantTools() ?? [];
        $skills = app(\App\Services\AssistantSkills::class);
        $skillTool = $skills->realtimeTool($this->assistant);
        if ($skillTool) {
            $tools[] = $skillTool;
        }
        $fromSkills = $skills->lentTools($this->assistant);
        if ($fromSkills->isNotEmpty()) {
            $holder = new Assistant();
            $holder->setRelation('tools', $fromSkills);
            $tools = array_merge($tools, $holder->getRealtimeAssistantTools());
        }
        if (! $this->conversation || ! $this->assistant) {
            return $tools;
        }

        $lent = app(\App\Services\PlaybookToolAccess::class)->scopedTools($this->conversation, $this->assistant);
        if ($lent->isNotEmpty()) {
            $holder = new Assistant();
            $holder->setRelation('tools', $lent);
            $tools = array_merge($tools, $holder->getRealtimeAssistantTools());
        }

        foreach (app(OrchestratorService::class)->metaToolSchemas($this->conversation, $this->assistant) as $meta) {
            $fn = $meta['function'] ?? null;
            if (! is_array($fn) || empty($fn['name'])) {
                continue;
            }
            $tools[] = [
                'type' => 'function',
                'name' => $fn['name'],
                'description' => $fn['description'] ?? $fn['name'],
                'parameters' => $fn['parameters'] ?? ['type' => 'object', 'properties' => (object) []],
            ];
        }

        $tools = app(\App\Services\PlaybookVoiceSession::class)->mergeTools($tools);
        // A tool lent by both a job and a skill must appear once.
        $seen = [];

        return array_values(array_filter($tools, function (array $tool) use (&$seen) {
            $name = $tool['name'] ?? '';
            if ($name === '' || isset($seen[$name])) {
                return false;
            }
            $seen[$name] = true;

            return true;
        }));
    }

    private function maybeFollowOrchestratorRoute(?string $toolName, $data): void
    {
        if (! in_array($toolName, ['orchestrator_route_to', 'orchestrator_return_home'], true)) {
            return;
        }
        $assistantId = is_array($data) ? ($data['data']['assistant_id'] ?? null) : null;
        if (! $assistantId) {
            return;
        }
        $next = Assistant::with(['tools.toolParameters'])->find($assistantId);
        if ($next) {
            $this->updateAssistant($next);
        }
    }

    /**
     * verify_admin_caller and switch_admin_mode check the call server-side. Only their results can switch modes.
     */
    private function maybeEnterAdminMode(?string $toolName, $data): void
    {
        if (! in_array($toolName, ['verify_admin_caller', 'switch_admin_mode'], true)
            || ! is_array($data)
            || ($data['data']['admin_mode'] ?? false) !== true) {
            return;
        }
        $assistantId = (int) ($data['data']['switch_assistant_id'] ?? 0);
        if (! app(\App\Services\AdminCaller::class)->isAdminAssistant($assistantId)) {
            return;
        }
        $next = Assistant::with(['tools.toolParameters'])->find($assistantId);
        if ($next && (int) $next->id !== (int) $this->assistant?->id) {
            $this->updateAssistant($next);
        }
    }

    private function maybeSwitchAssistantOnSuccess(?string $toolName, $data): void
    {
        if (!$toolName || !$this->assistant?->success_tool_id) {
            return;
        }

        $successTool = Tool::find($this->assistant->success_tool_id);
        if (!$successTool || $successTool->name !== $toolName) {
            return;
        }

        $succeeded = is_array($data) && (($data['success'] ?? false) === true || ($data['status'] ?? null) === 'success');
        if (!$succeeded) {
            return;
        }

        if ($this->assistant->success_assistant_id) {
            $next = Assistant::with(['tools.toolParameters'])->find($this->assistant->success_assistant_id);
            if ($next) {
                $this->updateAssistant($next);
            }
            return;
        }

        $this->requestEndCall();
    }

    public function updateAssistant(Assistant $newAssistant): void
    {
        Log::info("[OPENAI RELAY V2] Switching assistant", [
            'room' => $this->room,
            'from' => $this->assistant->id,
            'to' => $newAssistant->id,
            'to_name' => $newAssistant->name,
        ]);

        $newAssistant->load(['tools.toolParameters']);
        $this->assistant = $newAssistant;

        if ($this->conversation) {
            $this->conversation->assistant_id = $newAssistant->id;
            $this->conversation->save();
        }

        $this->configureOpenAISession();
    }

    private function transcriptFromEvent(array $message): string
    {
        if (!empty($message['transcript']) && is_string($message['transcript'])) {
            return $message['transcript'];
        }
        $item = $message['item'] ?? [];
        if (!empty($item['transcript']) && is_string($item['transcript'])) {
            return $item['transcript'];
        }
        $content = $item['content'] ?? $message['content'] ?? [];
        if (is_array($content)) {
            foreach ($content as $part) {
                if (is_array($part) && !empty($part['transcript']) && is_string($part['transcript'])) {
                    return $part['transcript'];
                }
            }
        }

        return '';
    }

    private function persistVoiceTranscript(string $role, string $text): void
    {
        $text = trim($text);
        if ($text === '' || !$this->conversation) {
            return;
        }

        $key = $role . ':' . md5($text);
        if (isset($this->persistedTranscripts[$key])) {
            return;
        }
        $this->persistedTranscripts[$key] = true;

        $this->conversation->addMessage($role, json_encode([
            'text' => $text,
            'source' => 'voice',
        ]));
    }

    private function sendEndCall(): void
    {
        if (!$this->bareConn) {
            return;
        }

        $this->bareConn->send(json_encode([
            'type' => 'end_call',
            'room' => $this->room,
            'timestamp' => date('Y-m-d H:i:s.u'),
        ]));
    }
} 