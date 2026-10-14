<?php

namespace App\Http\Controllers;

use App\Exceptions\TokenBudgetExceeded;
use App\Models\AiModel;
use App\Models\Assistant;
use App\Models\Pipeline;
use App\Models\Stage;
use App\Services\AssistantChatService;
use App\Services\ConversationPathTextRunner;
use App\Services\TokenBudget;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\Request;
use App\Services\ConversationManager;
use App\Models\Conversation;
use App\Models\UsageEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ConversationController extends Controller
{
    public function __construct(
        protected ConversationManager $conversationManager,
        protected AssistantChatService $chatService,
        protected ConversationPathTextRunner $pathRunner,
    ) {
    }




    public function signalRelay(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('update', $conversation);

        $relay = app(\App\Services\SignalRelay::class);
        if ($request->boolean('attached')) {
            $relay->attach($conversation);
        } else {
            $relay->detach($conversation);
        }

        return response()->json([
            'signal_relay' => (bool) $conversation->fresh()->signal_relay,
            'signal_room' => (string) config('signal.group_name'),
        ]);
    }

    private function relayTypedMessage(Conversation $conversation, string $message, $user): void
    {
        if (! $conversation->signal_relay) {
            return;
        }

        try {
            app(\App\Services\SignalRelay::class)->relayOutbound(
                $conversation,
                $message,
                (string) ($user->name ?? config('signal.sender_name'))
            );
        } catch (\RuntimeException $e) {
            $conversation->addMessage('assistant', 'Could not send to RichBot9000Admin. '.$e->getMessage());
        }
    }

    // Fetch a specific assistant by ID
    public function show($id)
    {
        $conversation = Conversation::with(['assistant', 'pipeline', 'model', 'orchestrator:id,name,slug,is_default', 'aiJob.steps.assistant:id,name', 'aiJob.playbook:id,name,slug'])
            ->findOrFail($id);

        $this->authorize('view', $conversation);


        $model = AiModel::find($conversation->model_id);

        return response()->json([
            'id' => $conversation->id,
            'title' => $conversation->title,
            'type' => $conversation->type,
            'status' => $conversation->status,
            'signal_relay' => (bool) $conversation->signal_relay,
            'signal_room' => (string) config('signal.group_name'),
            'model' => $model ? "{$model->type}: {$model->name}" : null,

            'assistant' => $conversation->assistant ? $conversation->assistant->name : null,
            'assistant_id' => $conversation->assistant_id,
            'orchestrator_id' => $conversation->orchestrator_id,
            'orchestrator' => $conversation->orchestrator ? [
                'id' => $conversation->orchestrator->id,
                'name' => $conversation->orchestrator->name,
                'slug' => $conversation->orchestrator->slug,
                'is_default' => (bool) $conversation->orchestrator->is_default,
            ] : null,
            'conversation_path_id' => $conversation->conversation_path_id,
            'pipeline' => $conversation->pipeline ? $conversation->pipeline->name : null,
            'active_tools' => $conversation->active_tools ?? [],
            'system_message' => $conversation->system_messages,
            'created_at' => $conversation->created_at,
            'updated_at' => $conversation->updated_at,
            'ai_job' => app(\App\Services\AiJobService::class)->present($conversation->aiJob ?: app(\App\Services\AiJobService::class)->forConversation($conversation)),
            'usage' => (UsageEvent::statsForConversationIds([$conversation->id])[$conversation->id] ?? [
                'tokens' => 0,
                'audio_ms' => 0,
                'images' => 0,
                'events' => 0,
            ]),
        ]);
    }





    /**
     * Create a new conversation.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */

    public function store(Request $request)
    {
        // Validate input
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'type' => 'required|string|max:32',
            'model_id' => 'required|integer|exists:models,id',
            'assistant_id' => 'nullable|integer|exists:assistants,id',
            'pipeline_id' => 'nullable|integer|exists:pipelines,id',
            'active_tools' => 'nullable|array',
            'active_tools.*' => 'string',
            'system_message' => 'nullable|string',
        ]);

        // Create conversation
        $conversation = new Conversation();
        $conversation->id = (string) \Illuminate\Support\Str::uuid();
        $conversation->user_id = $request->user()->id;
        $conversation->title = $validated['title'];
        $conversation->type = $validated['type'];
        $conversation->model_id = $validated['model_id'];
        $conversation->assistant_id = $validated['assistant_id'] ?? null;
        $conversation->pipeline_id = $validated['pipeline_id'] ?? null;
        $conversation->active_tools = $validated['active_tools'] ?? null;
        $conversation->system_message = $validated['system_message'] ?? null;
        $conversation->save();


        if($conversation->system_message){

            $conversation->addMessage('system',$conversation->system_message);

        }

        if($conversation->assistant){

            $conversation->addMessage('system',$conversation->assistant->system_message);

        }

        $messages = $conversation->messages()->orderBy('created_at')->get();

        $conversation->messages = $messages;

        return response()->json([
            'status' => 'success',
            'conversation' => $conversation,
            'conversation_id' => $conversation->id,
        ]);
    }



    public function createPipelineConversation(Request $request, Pipeline $pipeline)
    {


        try {

            $stage = Stage::where('pipeline_id',$pipeline->id)->orderBy('order')->first();


            $conversation = Conversation::create([
                'title' => $pipeline->name,
                'pipeline_id'=>$pipeline->id,
                'stage_id' => $stage->id,
                //'system_message' => $assistant->systemMessage,
            ]);

            return response()->json([
                'success' => true,
                'conversation_id' => $conversation->id,
                'conversation' => $conversation,
                'message' => 'Conversation created successfully',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create conversation: ' . $e->getMessage(),
            ], 500);
        }
    }


    public function createAssistantConversation(Request $request, Assistant $assistant)
    {
        $user = $request->user();
        if ($user && ! CatalogAccess::mayUseAssistant($user, $assistant)) {
            abort(403, 'You cannot start a chat with this assistant.');
        }

        try {
            $conversation = Conversation::create([
                'title' => $assistant->name,
                'assistant_id' => $assistant->id,
                'user_id' => $user?->id,
                'type' => 'chat',
                'status' => 'active',
                'model_id' => $assistant->model_id,
                'system_message' => $assistant->system_message,
            ]);

            if ($assistant->system_message) {
                $conversation->addMessage('system', $assistant->system_message);
            }

            return response()->json([
                'success' => true,
                'conversation_id' => $conversation->id,
                'conversation' => $conversation,
                'message' => 'Conversation created successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create conversation: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function createPathConversation(Request $request, $id)
    {
        $path = \App\Models\ConversationPath::findOrFail($id);
        if (!$this->pathRunner->isChatCapable($path)) {
            return response()->json([
                'success' => false,
                'error' => 'This conversation path has no assistant node, so it cannot run as text chat. Use it for a voice call instead.',
            ], 422);
        }

        try {
            $conversation = $this->pathRunner->startChat($request->user(), $path);
            $messages = $conversation->messages()->orderBy('created_at')->get();

            return response()->json([
                'success' => true,
                'conversation_id' => $conversation->id,
                'conversation' => $conversation,
                'messages' => $messages,
                'message' => 'Path chat started',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to start path chat: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function createConversation(Request $request)
    {
        $assistantType = $request->input('assistant_type');

        $title = $request->input('title', 'New Conversation');

        $assistant = Assistant::where('name',$assistantType)->first();

        // Define default tools and system messages based on assistant type
        $assistantId = $request->input('assistant_id');

        if(!$assistant && $assistantId){

            $assistant = Assistant::find($assistantId);

        }



        try {


            $conversation = Conversation::create([
                'title' => $title,
                'assistant_type' => $assistantType,
                'active_tools' => $assistant->tools()->pluck('name')->toArray(),
                'system_message' => $assistant->systemMessage,
            ]);

            // Optionally, add a system message for the assistant's introduction
            $this->conversationManager->addMessage($conversation->id, 'system', "Assistant of type '{$assistantType}' initialized.");

            return response()->json([
                'success' => true,
                'conversation_id' => $conversation->id,
                'message' => 'Conversation created successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create conversation: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send a message within a conversation.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendMessage(Request $request, $id = null)
    {
        $conversationId = $id ?: $request->input('conversation_id');
        $userMessage = $request->input('message');

        if (!$conversationId || !$userMessage) {
            return response()->json([
                'success' => false,
                'error' => 'Missing required parameters: conversation_id, message',
            ], 400);
        }

        try {
            $conversation = Conversation::find($conversationId);
            if (!$conversation) {
                return response()->json([
                    'success' => false,
                    'error' => 'Conversation not found',
                ], 404);
            }

            $this->authorize('update', $conversation);
            if ($denied = $this->rejectReadOnly($conversation)) {
                return $denied;
            }
            $actor = $request->user() ?? $conversation->user;
            if ($denied = $this->rejectTokenBudget($actor)) {
                return $denied;
            }
            $conversation->addMessage('user', $userMessage);
            $this->relayTypedMessage($conversation, (string) $userMessage, $request->user() ?? $conversation->user);

            [$assistant, $stage] = $this->resolveTurnAssistant($conversation);

            if (!$assistant) {
                return response()->json([
                    'success' => false,
                    'error' => 'This conversation has no assistant.',
                ], 422);
            }

            $this->chatService->runTurn(
                $conversation,
                $assistant,
                $request->user() ?? $conversation->user,
                $stage
            );

            $messagesArray = $conversation->messages()->orderBy('created_at')->get();

            return response()->json([
                'success' => true,
                'status' => 'success',
                'conversation' => $conversation,
                'messages' => $messagesArray,
            ]);
        } catch (TokenBudgetExceeded $e) {
            return response()->json($e->toArray(), 402);
        } catch (\Exception $e) {
            Log::error('Failed to send message', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Failed to send message: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function sendMessageStream(Request $request, $id = null)
    {
        $conversationId = $id ?: $request->input('conversation_id');
        $userMessage = $request->input('message');
        $continueJob = $request->boolean('continue_job');

        if (!$conversationId || (!$userMessage && ! $continueJob)) {
            return response()->json([
                'success' => false,
                'error' => 'Missing required parameters: conversation_id, message',
            ], 400);
        }

        $conversation = Conversation::find($conversationId);
        if (!$conversation) {
            return response()->json([
                'success' => false,
                'error' => 'Conversation not found',
            ], 404);
        }

        $this->authorize('update', $conversation);
        if ($denied = $this->rejectReadOnly($conversation)) {
            return $denied;
        }
        $user = $request->user() ?? $conversation->user;
        if ($denied = $this->rejectTokenBudget($user)) {
            return $denied;
        }
        $jobs = app(\App\Services\AiJobService::class);
        if ($continueJob) {
            if ($jobs->wantsContinue($conversation)) {
                $jobs->injectBrief($conversation);
            } else {
                return response()->stream(function () use ($jobs, $conversation) {
                    $job = $jobs->present($jobs->forConversation($conversation));
                    echo 'data: ' . json_encode(['type' => 'job', 'job' => $job]) . "\n\n";
                    echo 'data: ' . json_encode(['type' => 'done']) . "\n\n";
                    flush();
                }, 200, [
                    'Content-Type' => 'text/event-stream; charset=UTF-8',
                    'Cache-Control' => 'no-cache, no-transform',
                    'X-Accel-Buffering' => 'no',
                    'Connection' => 'keep-alive',
                ]);
            }
        } else {
            $conversation->addMessage('user', $userMessage);
            $this->relayTypedMessage($conversation, (string) $userMessage, $user);
            $direct = $this->chatService->directEasyReply($conversation, $user, (string) $userMessage);
            if (is_string($direct) && $direct !== '') {
                $conversation->addMessage('assistant', $direct);

                return $this->streamPendingDeleteReply([
                    'said' => $direct,
                    'token' => '',
                    'decision' => '',
                ]);
            }
            $pendingReply = $this->chatService->acceptPendingDeleteReply($conversation->fresh(), $user, (string) $userMessage);
            if ($pendingReply !== null) {
                return $this->streamPendingDeleteReply($pendingReply);
            }
        }

        [$assistant, $stage] = $this->resolveTurnAssistant($conversation);
        if (!$assistant) {
            return response()->json([
                'success' => false,
                'error' => 'This conversation has no assistant.',
            ], 422);
        }

        $user = $request->user() ?? $conversation->user;
        $continueOnly = $continueJob && app(\App\Services\AiJobService::class)->wantsContinue($conversation);

        return response()->stream(function () use ($conversation, $assistant, $user, $stage, $continueOnly) {
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', false);
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            ignore_user_abort(false);
            try {
                $emit = function (array $event) {
                    echo 'data: ' . json_encode($event) . "\n\n";
                    if (ob_get_level()) {
                        @ob_flush();
                    }
                    flush();
                };
                if ($continueOnly) {
                    $this->chatService->continueJobStream($conversation, $user, $stage, $emit);
                } else {
                    $this->chatService->runTurnStream(
                        $conversation,
                        $assistant,
                        $user,
                        $stage,
                        $emit
                    );
                }
            } catch (TokenBudgetExceeded $e) {
                echo 'data: ' . json_encode($e->toStreamEvent()) . "\n\n";
                flush();
            } catch (\Throwable $e) {
                Log::error('Failed to stream message', [
                    'error' => $e->getMessage(),
                ]);
                echo 'data: ' . json_encode([
                    'type' => 'error',
                    'error' => $e->getMessage(),
                ]) . "\n\n";
                flush();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * @param  array<string, mixed>  $pendingReply
     */
    protected function streamPendingDeleteReply(array $pendingReply)
    {
        return response()->stream(function () use ($pendingReply) {
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', false);
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            if (($pendingReply['token'] ?? '') === '' && empty($pendingReply['message'])) {
                echo 'data: ' . json_encode([
                    'type' => 'delta',
                    'content' => (string) ($pendingReply['said'] ?? ''),
                ]) . "\n\n";
                echo 'data: ' . json_encode(['type' => 'done']) . "\n\n";
                flush();

                return;
            }
            $payload = ['type' => 'tool', 'replace' => true];
            if (! empty($pendingReply['message'])) {
                $payload['message'] = $pendingReply['message'];
            }
            if (! empty($pendingReply['navigate'])) {
                $payload['navigate'] = $pendingReply['navigate'];
            }
            echo 'data: ' . json_encode($payload) . "\n\n";
            echo 'data: ' . json_encode([
                'type' => 'confirm_resolved',
                'token' => $pendingReply['token'] ?? '',
                'decision' => $pendingReply['decision'] ?? '',
            ]) . "\n\n";
            echo 'data: ' . json_encode([
                'type' => 'delta',
                'content' => (string) ($pendingReply['said'] ?? ''),
            ]) . "\n\n";
            echo 'data: ' . json_encode(['type' => 'done']) . "\n\n";
            flush();
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    protected function resolveTurnAssistant(Conversation $conversation): array
    {
        $stage = null;
        $assistant = null;

        if ($conversation->pipeline) {
            if (!$conversation->stage) {
                $stage = Stage::where('pipeline_id', $conversation->pipeline->id)->orderBy('order')->first();
                $conversation->stage_id = $stage?->id;
                $conversation->save();
            } else {
                $stage = $conversation->stage;
            }

            if ($stage && $stage->assistants()->count() > 0) {
                $assistant = $stage->assistants()->first();
                $conversation->assistant_id = $assistant->id;
                $conversation->save();
            }
        } elseif ($conversation->assistant) {
            $assistant = $conversation->assistant;
        } elseif ($conversation->conversation_path_id) {
            $path = $conversation->conversationPath;
            $assistantId = $path ? $this->pathRunner->firstAssistantId($path) : null;
            $assistant = $assistantId ? Assistant::find($assistantId) : null;
            if ($assistant) {
                $conversation->assistant_id = $assistant->id;
                $conversation->save();
            }
        }

        return [$assistant, $stage];
    }

    public function startVoiceSession(Request $request, $id)
    {
        $conversation = Conversation::find($id);
        if (!$conversation) {
            return response()->json([
                'success' => false,
                'error' => 'Conversation not found',
            ], 404);
        }

        $this->authorize('update', $conversation);
        if ($denied = $this->rejectReadOnly($conversation)) {
            return $denied;
        }
        if (!$request->user()) {
            return response()->json([
                'success' => false,
                'error' => 'Sign in to talk.',
            ], 401);
        }
        if ($denied = $this->rejectTokenBudget($request->user())) {
            return $denied;
        }
        [$assistant] = $this->resolveTurnAssistant($conversation);
        if (!$assistant) {
            return response()->json([
                'success' => false,
                'error' => 'This conversation has no assistant to talk with.',
            ], 422);
        }

        $ticket = Str::random(48);
        Cache::put('voice_ticket:'.$ticket, [
            'user_id' => $request->user()->id,
            'conversation_id' => $conversation->id,
            'assistant_id' => $assistant->id,
        ], now()->addMinutes(2));

        return response()->json([
            'success' => true,
            'ticket' => $ticket,
            'assistant_id' => $assistant->id,
            'conversation_id' => $conversation->id,
            'ws_url' => 'wss://'.config('app.domain').':'.config('app.ws_port_alt').'/webclient/'.$assistant->id,
        ]);
    }

    /**
     * Retrieve all messages within a conversation.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getMessages(Request $request, $id = null)
    {


        $conversationId = ($id) ? $id : $request->input('conversation_id');

        if (!$conversationId) {
            return response()->json([
                'success' => false,
                'error' => 'Missing required parameter: conversation_id',
            ], 400);
        }

        try {
            $conversation = Conversation::find($conversationId);

            if (!$conversation) {
                return response()->json([
                    'success' => false,
                    'error' => 'Conversation not found',
                ], 404);
            }

            $messages = $conversation->messages()->orderBy('created_at')->get();

            return response()->json([
                'success' => true,
                'messages' => $messages,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to retrieve messages: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Switch the assistant type for an ongoing conversation.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function switchAssistant(Request $request)
    {
        $conversationId = $request->input('conversation_id');
        $assistantType = $request->input('assistant_type');

        if (!$conversationId || !$assistantType) {
            return response()->json([
                'success' => false,
                'error' => 'Missing required parameters: conversation_id, assistant_type',
            ], 400);
        }

        try {
            $conversation = Conversation::find($conversationId);

            if (!$conversation) {
                return response()->json([
                    'success' => false,
                    'error' => 'Conversation not found',
                ], 404);
            }

            // Update tools and system messages based on the new assistant type
            $tools = $this->getToolsForAssistant($assistantType);
            $systemMessages = $this->getSystemMessagesForAssistant($assistantType);

            $conversation->update([
                'assistant_type' => $assistantType,
                'active_tools' => $tools,
                'system_message' => $systemMessages,
            ]);

            // Add a system message indicating the switch
            $this->conversationManager->addMessage($conversationId, 'system', "Assistant switched to: {$assistantType}");

            return response()->json([
                'success' => true,
                'message' => "Assistant switched to: {$assistantType}",
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to switch assistant: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Helper method to get tools based on assistant type.
     *
     * @param string $assistantType
     * @return array
     */
    protected function getToolsForAssistant($assistantType)
    {
        switch ($assistantType) {
            case 'task_manager':
                return ['create_task', 'update_task', 'delete_task', 'list_tasks'];
            case 'project_manager':
                return ['create_project', 'update_project', 'delete_project', 'list_projects'];
            default:
                return []; // Default assistant has no special tools
        }
    }

    /**
     * Helper method to get system messages based on assistant type.
     *
     * @param string $assistantType
     * @return array
     */
    protected function getSystemMessagesForAssistant($assistantType)
    {
        switch ($assistantType) {
            case 'task_manager':
                return ['You are a task management assistant. You help users manage tasks.'];
            case 'project_manager':
                return ['You are a project management assistant. You help users manage projects.'];
            default:
                return ['You are an AI assistant ready to help.'];
        }
    }

    /**
     * Display a listing of conversations.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        try {
            $query = Conversation::with(['assistant', 'pipeline', 'messages' => function($q) {
                $q->orderBy('created_at', 'desc')->limit(1);
            }]);

            $user = $request->user();
            if ($user && ($request->boolean('mine') || (!$user->isAdmin() && $user->id !== 1))) {
                $query->where('user_id', $user->id);
            }

            // Add filters if provided
            if ($request->filled('type')) {
                $query->where('type', $request->type);
            }

            if ($request->filled('assistant_id')) {
                $query->where('assistant_id', $request->assistant_id);
            }
            
            if ($request->has('assistant_type')) {
                $query->where('assistant_type', $request->assistant_type);
            }

            if ($request->filled('q')) {
                $needle = '%'.$request->string('q').'%';
                $query->where(function ($inner) use ($needle) {
                    $inner->where('title', 'like', $needle)
                        ->orWhere('type', 'like', $needle)
                        ->orWhereHas('assistant', function ($assistant) use ($needle) {
                            $assistant->where('name', 'like', $needle);
                        });
                });
            }

            $perPage = min(50, max(10, (int) $request->input('per_page', 20)));
            $conversations = $query->orderBy('updated_at', 'desc')
                ->paginate($perPage);
            $tokenStats = Conversation::tokenStatsForIds($conversations->getCollection()->pluck('id'));
            $usageStats = UsageEvent::statsForConversationIds($conversations->getCollection()->pluck('id'));

            return response()->json([
                'success' => true,
                'conversations' => $conversations->map(function($conversation) use ($tokenStats, $usageStats) {
                    $usage = $tokenStats[$conversation->id] ?? ['messages' => 0, 'chars' => 0, 'tokens' => 0];
                    $billed = $usageStats[$conversation->id] ?? ['tokens' => 0, 'audio_ms' => 0, 'images' => 0, 'events' => 0];
                    return [
                        'id' => $conversation->id,
                        'title' => $conversation->title,
                        'type' => $conversation->type,
                        'assistant_name' => $conversation->assistant ? $conversation->assistant->name : null,
                        'pipeline_name' => $conversation->pipeline ? $conversation->pipeline->name : null,
                        'last_message' => $conversation->messages->first() ? [
                            'content' => $conversation->messages->first()->content,
                            'role' => $conversation->messages->first()->role,
                            'created_at' => $conversation->messages->first()->created_at
                        ] : null,
                        'created_at' => $conversation->created_at,
                        'updated_at' => $conversation->updated_at,
                        'status' => $conversation->status,
                        'messages' => $usage['messages'],
                        'tokens' => $usage['tokens'],
                        'billed_tokens' => $billed['tokens'],
                        'audio_ms' => $billed['audio_ms'],
                        'images' => $billed['images'],
                    ];
                }),
                'pagination' => [
                    'current_page' => $conversations->currentPage(),
                    'last_page' => $conversations->lastPage(),
                    'per_page' => $conversations->perPage(),
                    'total' => $conversations->total()
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to retrieve conversations: ' . $e->getMessage()
            ], 500);
        }
    }

    private function rejectReadOnly(Conversation $conversation): ?\Illuminate\Http\JsonResponse
    {
        if ($conversation->isTeleprompter()) {
            return response()->json([
                'success' => false,
                'error' => 'Teleprompter conversations are read-only.',
            ], 422);
        }

        return null;
    }

    private function rejectTokenBudget($user): ?\Illuminate\Http\JsonResponse
    {
        try {
            TokenBudget::assertCanSpend($user?->id);
        } catch (TokenBudgetExceeded $e) {
            return response()->json($e->toArray(), 402);
        }

        return null;
    }
}
