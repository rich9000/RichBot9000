<?php

namespace App\Services;

use App\Models\AiModel;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Stage;
use App\Models\User;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class AssistantChatService
{
    public function __construct(private ToolDispatcher $dispatcher)
    {
    }

    public function runTurn(Conversation $conversation, Assistant $assistant, ?User $user, ?Stage $stage = null): string
    {
        $assistant->loadMissing(['tools.parameters', 'successTool', 'model']);

        return UsageContext::using($user?->id, $conversation->id, function () use ($conversation, $assistant, $user, $stage) {
        UsageContext::setAssistant((int) $assistant->id);
        $target = $this->resolveChatModel($assistant, $conversation);
        $openai = (new OpenAIAssistant())->forProvider($target['provider']);
        $payloadMessages = $this->buildMessages($conversation, $assistant, $stage);
        $tools = $this->toolsFor($assistant, $conversation);
        $assistantText = '';

        for ($round = 0; $round < 8; $round++) {
            $payload = [
                'model' => $target['model'],
                'messages' => $payloadMessages,
            ];
            if ($tools) {
                $payload['tools'] = $tools;
                $payload['tool_choice'] = 'auto';
            }

            $response = $openai->chatCompletions($payload);
            $choice = $response['choices'][0]['message'] ?? null;
            if (!$choice) {
                throw new \RuntimeException('OpenAI returned no message.');
            }

            $payloadMessages[] = $choice;
            $toolCalls = $choice['tool_calls'] ?? [];

            if (!$toolCalls) {
                $assistantText = (string) ($choice['content'] ?? '');
                break;
            }

            foreach ($toolCalls as $call) {
                $output = $this->runToolCall($call, $user, $assistant, $conversation, $stage);
                $payloadMessages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => $output,
                ];
            }
        }

        if ($assistantText !== '') {
            $conversation->addMessage('assistant', $assistantText);
        }

        $this->continueJobTurns($conversation, $user, $stage, $assistant->id, null);

        return $assistantText;
        });
    }

    public function runTurnStream(Conversation $conversation, Assistant $assistant, ?User $user, ?Stage $stage, callable $emit): string
    {
        $assistant->loadMissing(['tools.parameters', 'successTool', 'model']);

        return UsageContext::using($user?->id, $conversation->id, function () use ($conversation, $assistant, $user, $stage, $emit) {
        UsageContext::setAssistant((int) $assistant->id);
        $target = $this->resolveChatModel($assistant, $conversation);
        $openai = (new OpenAIAssistant())->forProvider($target['provider']);
        $payloadMessages = $this->buildMessages($conversation, $assistant, $stage);
        $tools = $this->toolsFor($assistant, $conversation);
        $assistantText = '';

        for ($round = 0; $round < 8; $round++) {
            if (connection_aborted()) {
                break;
            }
            $payload = [
                'model' => $target['model'],
                'messages' => $payloadMessages,
            ];
            if ($tools) {
                $payload['tools'] = $tools;
                $payload['tool_choice'] = 'auto';
            }

            $emit(['type' => 'status', 'message' => $round === 0 ? 'Thinking…' : 'Using tools…']);

            $choice = $openai->chatCompletionsStream($payload, function (string $delta) use ($emit) {
                $emit(['type' => 'delta', 'content' => $delta]);
            });

            $payloadMessages[] = $choice;
            $toolCalls = $choice['tool_calls'] ?? [];

            if (!$toolCalls) {
                $assistantText = (string) ($choice['content'] ?? '');
                break;
            }

            foreach ($toolCalls as $call) {
                if (connection_aborted()) {
                    break 2;
                }
                $output = $this->runToolCall($call, $user, $assistant, $conversation, $stage);
                $payloadMessages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => $output,
                ];
                $last = $conversation->messages()->where('role', 'tool')->latest('id')->first();
                if ($last) {
                    $payload = ['type' => 'tool', 'message' => $last];
                    $decoded = json_decode($output, true);
                    $navigate = null;
                    if (is_array($decoded)) {
                        $navigate = $decoded['data']['navigate']
                            ?? app(EasyModeService::class)->navigateFromTool($call['function']['name'] ?? '', $decoded);
                    }
                    if ($navigate) {
                        $payload['navigate'] = $navigate;
                    }
                    if (is_array($decoded['data'] ?? null) && ! empty($decoded['data']['assistant_id'])) {
                        $payload['assistant'] = [
                            'id' => $decoded['data']['assistant_id'],
                            'name' => $decoded['data']['assistant_name'] ?? null,
                        ];
                    }
                    if (! empty($decoded['data']['layout'])) {
                        $payload['layout'] = $decoded['data']['layout'];
                    }
                    $job = app(AiJobService::class)->present(app(AiJobService::class)->forConversation($conversation));
                    if ($job) {
                        $payload['job'] = $job;
                    }
                    $emit($payload);
                }
            }
        }

        if ($assistantText !== '') {
            $conversation->addMessage('assistant', $assistantText);
        }

        $this->continueJobTurns($conversation, $user, $stage, $assistant->id, $emit);

        if (!connection_aborted()) {
            $emit(['type' => 'done']);
        }

        return $assistantText;
        });
    }

    public function continueJobStream(Conversation $conversation, ?User $user, ?Stage $stage, callable $emit): void
    {
        $this->continueJobTurns($conversation, $user, $stage, null, $emit);
        if (! connection_aborted()) {
            $emit(['type' => 'done']);
        }
    }

    /**
     * After Site Manager (or a department) yields, keep running the current job step
     * on the assigned assistant until approval, failure, done, or the same step repeats.
     */
    private function continueJobTurns(
        Conversation $conversation,
        ?User $user,
        ?Stage $stage,
        ?int $alreadyRanAssistantId,
        ?callable $emit
    ): void {
        $jobs = app(AiJobService::class);
        $lastStepId = null;
        for ($i = 0; $i < 6; $i++) {
            $conversation->refresh();
            if ($emit && connection_aborted()) {
                return;
            }
            if (! $jobs->wantsContinue($conversation)) {
                return;
            }
            $job = $jobs->forConversation($conversation);
            $step = $job?->currentStep ?: $job?->steps()->where('status', \App\Models\AiJobStep::STATUS_RUNNING)->first();
            if (! $step || (int) $step->id === (int) $lastStepId) {
                return;
            }
            $next = $jobs->continueAssistant($conversation);
            if (! $next) {
                return;
            }
            $lastStepId = $step->id;
            $jobs->injectBrief($conversation);
            $conversation->refresh();
            if ($emit) {
                $emit(['type' => 'status', 'message' => 'Working on '.$step->label.'…']);
                $presented = $jobs->present($job);
                if ($presented) {
                    $emit(['type' => 'job', 'job' => $presented]);
                }
                $emit([
                    'type' => 'assistant',
                    'assistant' => ['id' => $next->id, 'name' => $next->name],
                ]);
            }
            if ($emit) {
                $this->runNestedStream($conversation, $next, $user, $stage, $emit);
            } else {
                $this->runNestedTurn($conversation, $next, $user, $stage);
            }
        }
    }

    private function runNestedTurn(Conversation $conversation, Assistant $assistant, ?User $user, ?Stage $stage): void
    {
        UsageContext::setAssistant((int) $assistant->id);
        $assistant->loadMissing(['tools.parameters', 'successTool', 'model']);
        $target = $this->resolveChatModel($assistant, $conversation);
        $openai = (new OpenAIAssistant())->forProvider($target['provider']);
        $payloadMessages = $this->buildMessages($conversation, $assistant, $stage);
        $tools = $this->toolsFor($assistant, $conversation);
        $assistantText = '';
        for ($round = 0; $round < 8; $round++) {
            $payload = [
                'model' => $target['model'],
                'messages' => $payloadMessages,
            ];
            if ($tools) {
                $payload['tools'] = $tools;
                $payload['tool_choice'] = 'auto';
            }
            $response = $openai->chatCompletions($payload);
            $choice = $response['choices'][0]['message'] ?? null;
            if (! $choice) {
                break;
            }
            $payloadMessages[] = $choice;
            $toolCalls = $choice['tool_calls'] ?? [];
            if (! $toolCalls) {
                $assistantText = (string) ($choice['content'] ?? '');
                break;
            }
            foreach ($toolCalls as $call) {
                $output = $this->runToolCall($call, $user, $assistant, $conversation, $stage);
                $payloadMessages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => $output,
                ];
            }
        }
        if ($assistantText !== '') {
            $conversation->addMessage('assistant', $assistantText);
        }
    }

    private function runNestedStream(Conversation $conversation, Assistant $assistant, ?User $user, ?Stage $stage, callable $emit): void
    {
        UsageContext::setAssistant((int) $assistant->id);
        $assistant->loadMissing(['tools.parameters', 'successTool', 'model']);
        $target = $this->resolveChatModel($assistant, $conversation);
        $openai = (new OpenAIAssistant())->forProvider($target['provider']);
        $payloadMessages = $this->buildMessages($conversation, $assistant, $stage);
        $tools = $this->toolsFor($assistant, $conversation);
        $assistantText = '';
        for ($round = 0; $round < 8; $round++) {
            if (connection_aborted()) {
                break;
            }
            $payload = [
                'model' => $target['model'],
                'messages' => $payloadMessages,
            ];
            if ($tools) {
                $payload['tools'] = $tools;
                $payload['tool_choice'] = 'auto';
            }
            $emit(['type' => 'status', 'message' => $round === 0 ? 'Working…' : 'Using tools…']);
            $choice = $openai->chatCompletionsStream($payload, function (string $delta) use ($emit) {
                $emit(['type' => 'delta', 'content' => $delta]);
            });
            $payloadMessages[] = $choice;
            $toolCalls = $choice['tool_calls'] ?? [];
            if (! $toolCalls) {
                $assistantText = (string) ($choice['content'] ?? '');
                break;
            }
            foreach ($toolCalls as $call) {
                if (connection_aborted()) {
                    return;
                }
                $output = $this->runToolCall($call, $user, $assistant, $conversation, $stage);
                $payloadMessages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => $output,
                ];
                $last = $conversation->messages()->where('role', 'tool')->latest('id')->first();
                if ($last) {
                    $payload = ['type' => 'tool', 'message' => $last];
                    $decoded = json_decode($output, true);
                    $navigate = null;
                    if (is_array($decoded)) {
                        $navigate = $decoded['data']['navigate']
                            ?? app(EasyModeService::class)->navigateFromTool($call['function']['name'] ?? '', $decoded);
                    }
                    if ($navigate) {
                        $payload['navigate'] = $navigate;
                    }
                    if (is_array($decoded['data'] ?? null) && ! empty($decoded['data']['assistant_id'])) {
                        $payload['assistant'] = [
                            'id' => $decoded['data']['assistant_id'],
                            'name' => $decoded['data']['assistant_name'] ?? null,
                        ];
                    }
                    if (! empty($decoded['data']['layout'])) {
                        $payload['layout'] = $decoded['data']['layout'];
                    }
                    $job = app(AiJobService::class)->present(app(AiJobService::class)->forConversation($conversation));
                    if ($job) {
                        $payload['job'] = $job;
                    }
                    $emit($payload);
                }
            }
        }
        if ($assistantText !== '') {
            $conversation->addMessage('assistant', $assistantText);
        }
    }

    public function resolveChatModel(?Assistant $assistant, Conversation $conversation): array
    {
        $assistant?->loadMissing('aiModel');
        $rows = [
            $assistant?->aiModel,
            $conversation->model_id ? AiModel::find($conversation->model_id) : null,
        ];

        foreach ($rows as $row) {
            if ($row && filled($row->provider) && filled($row->api_model)) {
                return [
                    'provider' => $row->provider,
                    'model' => $row->api_model,
                ];
            }
        }

        return [
            'provider' => config('services.llm.provider', 'openai'),
            'model' => config('services.llm.model', 'gpt-4o-mini'),
        ];
    }

    private function toolsFor(Assistant $assistant, ?Conversation $conversation = null): array
    {
        $tools = $assistant->generateTools()->map(function ($tool) {
            unset($tool['function']['strict']);
            if (!empty($tool['function']['name'])) {
                $tool['function']['name'] = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tool['function']['name']);
            }
            return $tool;
        })->values()->all();

        $skills = app(AssistantSkills::class);
        $skillTool = $skills->chatTool($assistant);
        if ($skillTool) {
            $tools[] = $skillTool;
        }
        $fromSkills = $skills->lentTools($assistant);
        if ($fromSkills->isNotEmpty()) {
            $holder = new Assistant();
            $holder->setRelation('tools', $fromSkills);
            foreach ($holder->generateTools() as $tool) {
                unset($tool['function']['strict']);
                $tool['function']['name'] = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $tool['function']['name']);
                $tools[] = $tool;
            }
        }

        if ($conversation) {
            $lent = app(PlaybookToolAccess::class)->scopedTools($conversation, $assistant);
            if ($lent->isNotEmpty()) {
                $holder = new Assistant();
                $holder->setRelation('tools', $lent);
                foreach ($holder->generateTools() as $tool) {
                    unset($tool['function']['strict']);
                    $tool['function']['name'] = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) $tool['function']['name']);
                    $tools[] = $tool;
                }
            }
            $meta = app(OrchestratorService::class)->metaToolSchemas($conversation, $assistant);
            $jobMeta = app(AiJobService::class)->metaToolSchemas($conversation, $assistant);
            if ($meta || $jobMeta) {
                $tools = array_values(array_merge($tools, $meta, $jobMeta));
            }
        }

        // A tool lent by both a job and a skill must appear once.
        $seen = [];
        $tools = array_values(array_filter($tools, function (array $tool) use (&$seen) {
            $name = $tool['function']['name'] ?? '';
            if ($name === '' || isset($seen[$name])) {
                return $name === '';
            }
            $seen[$name] = true;

            return true;
        }));

        return $tools;
    }

    private function buildMessages(Conversation $conversation, Assistant $assistant, ?Stage $stage = null): array
    {
        $systemParts = $conversation->messages()
            ->where('role', 'system')
            ->orderBy('created_at')
            ->pluck('content')
            ->filter()
            ->all();

        if ($assistant->system_message) {
            $systemParts[] = $assistant->system_message;
        }
        $skillIndex = app(AssistantSkills::class)->indexText($assistant);
        if ($skillIndex !== '') {
            $systemParts[] = $skillIndex;
        }

        $messages = [];
        $system = trim(implode("\n\n", array_unique($systemParts)));
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        if (! empty($state['easy_mode']) || ! empty($conversation->orchestrator_id)) {
            $today = now('America/Chicago');
            $system .= "\n\nCurrent date in America/Chicago: ".$today->format('l, F j, Y')
                .'. Tomorrow is '.$today->copy()->addDay()->format('l, F j, Y')
                .'. Next Tuesday is '.$today->copy()->next(\Carbon\Carbon::TUESDAY)->format('l, F j, Y')
                .'. Use these dates for relative wording. Ignore any older date in this conversation. Pass appointment and meeting times as naive America/Chicago wall times with no offset.'
                .' A delete opens a confirmation on screen. Call the delete tool once and wait. Do not ask them to type yes. If they reply yes, confirm, or delete it while that confirmation is waiting, that is the same as pressing Delete. Do not say it was deleted until a tool result says success. A text, email, or call also opens a confirmation. Call that tool once and wait. Do not say it was sent until the tool result says success. Do not say a write is waiting for approval unless the tool result says pending_approval.';
        }
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }

        if ($stage && !empty($stage->files)) {
            foreach ($stage->files as $file) {
                $path = $file['file_path'] ?? $file['path'] ?? null;
                if (!$path || !Storage::exists($path)) {
                    continue;
                }
                $messages[] = [
                    'role' => 'user',
                    'content' => "Here is a file for additional context or information, use it to answer any questions.\n{$path}:\n" . Storage::get($path),
                ];
            }
        }

        $history = $conversation->messages()
            ->whereIn('role', ['user', 'assistant', 'tool'])
            ->orderBy('created_at')
            ->get();

        foreach ($history as $message) {
            $content = is_string($message->content) ? $message->content : json_encode($message->content);
            if ($content === '' || $content === null) {
                continue;
            }
            if ($message->role === 'tool') {
                $payload = json_decode($content, true);
                $name = is_array($payload) ? ($payload['name'] ?? 'tool') : 'tool';
                $result = is_array($payload) ? json_encode($payload['result'] ?? $payload) : $content;
                $messages[] = [
                    'role' => 'system',
                    'content' => "Tool {$name} returned: ".$result,
                ];
                continue;
            }
            $messages[] = [
                'role' => $message->role,
                'content' => $content,
            ];
        }

        return $messages;
    }

    private function runToolCall(
        array $call,
        ?User $user,
        Assistant $assistant,
        Conversation $conversation,
        ?Stage $stage = null
    ): string {
        $methodName = $call['function']['name'] ?? '';
        $methodArgs = json_decode($call['function']['arguments'] ?? '{}', true) ?: [];

        if (app(AssistantSkills::class)->isTool($methodName)) {
            $data = app(AssistantSkills::class)->open($assistant, $methodArgs['skill_id'] ?? null);
            $conversation->addMessage('tool', json_encode(['name' => $methodName, 'arguments' => $methodArgs, 'result' => $data]));

            return json_encode($data);
        }

        if ($methodName === 'stage_complete') {
            return json_encode(['message' => 'stage complete']);
        }
        if ($methodName === 'submit_context') {
            $content = $methodArgs['content'] ?? '';
            $conversation->addMessage('context', $content);
            return json_encode(['content' => $content]);
        }
        if ($methodName === 'add_context_message') {
            $conversation->addMessage('context', $methodArgs['context'] ?? '');
            return json_encode(['context' => $methodArgs['context'] ?? '']);
        }

        $orch = app(OrchestratorService::class);
        $jobs = app(AiJobService::class);
        if ($orch->isMetaTool($methodName) || $jobs->isMetaTool($methodName)) {
            if ($jobs->isMetaTool($methodName)) {
                $executor = new \App\Services\Executors\AiJobExecutor($user);
            } else {
                $executor = new \App\Services\Executors\OrchestratorExecutor($user);
            }
            $executor->setConversation($conversation);
            if (method_exists($executor, 'setUser')) {
                $executor->setUser($user);
            }
            if (! method_exists($executor, $methodName)) {
                $data = ['success' => false, 'error' => 'Unknown meta tool'];
            } else {
                $data = $executor->{$methodName}($methodArgs);
            }
            $conversation->addMessage('tool', json_encode([
                'name' => $methodName,
                'arguments' => $methodArgs,
                'result' => $data,
            ]));

            return is_string($data) ? $data : json_encode($data);
        }

        Log::info("Chat tool {$methodName}", $methodArgs);

        $scoped = $this->applyEasyModeScope($conversation, $methodName, $methodArgs);
        if (isset($scoped['confirm'])) {
            $data = $scoped['confirm'];
            if (isset($scoped['arguments']) && is_array($scoped['arguments'])) {
                $methodArgs = $scoped['arguments'];
            }
        } elseif (isset($scoped['error'])) {
            $data = $scoped;
        } else {
            $methodArgs = $scoped['arguments'];
            try {
                $data = $this->dispatcher->execute(
                    $methodName,
                    $user,
                    $methodArgs,
                    $assistant,
                    $conversation
                );
            } catch (\Throwable $e) {
                $data = ['error' => $e->getMessage()];
            }
        }

        if (is_array($data) && ! empty($data['pending_approval']) && ! empty($data['approval_id'])) {
            app(AiJobService::class)->notePendingApproval($conversation, (int) $data['approval_id'], $data);
        }

        $messageId = $conversation->addMessage('tool', json_encode([
            'name' => $methodName,
            'arguments' => $methodArgs,
            'result' => $data,
        ]));
        if (is_array($data) && ! empty($data['needs_delete_confirm']) && ! empty($data['confirm_token'])) {
            $this->attachEasyModeDeleteMessage($conversation, (string) $data['confirm_token'], (int) $messageId);
        }

        $this->easyModeFollow($conversation, $methodName, $data);

        $status = is_array($data) ? ($data['status'] ?? null) : null;
        if ($assistant->successTool && $methodName === $assistant->successTool->name && $status === 'success') {
            Log::info('Success tool called from chat completions');
        }
        if ($conversation->stage && $conversation->stage->successTool && $methodName === $conversation->stage->successTool->name && $status === 'success') {
            $next = $conversation->getNextStage();
            if ($next) {
                $conversation->stage_id = $next->id;
                $conversation->save();
            }
        }

        return is_string($data) ? $data : json_encode($data);
    }

    /**
     * @param  array<string, mixed>  $methodArgs
     * @return array{arguments: array<string, mixed>}|array{error: string, success: bool}
     */
    private function applyEasyModeScope(Conversation $conversation, string $methodName, array $methodArgs): array
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $scope = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        $pageKey = (string) ($scope['page'] ?? '');
        $page = $pageKey !== '' ? (config('easy_mode.pages.'.$pageKey) ?: []) : [];
        $lockKey = $page['lock_id'] ?? null;
        $lockId = ($lockKey && ! empty($scope[$lockKey])) ? (int) $scope[$lockKey] : 0;

        $surveyId = isset($scope['survey_id']) ? (int) $scope['survey_id'] : 0;
        if ($surveyId && ! $lockId) {
            $lockKey = 'survey_id';
            $lockId = $surveyId;
            $pageKey = $pageKey ?: 'survey-show';
        }

        if (in_array($methodName, ['update_display', 'get_display'], true) && ! empty($scope['display_name'])) {
            $methodArgs['display_name'] = $scope['display_name'];
        }
        if ($methodName === 'page_note_create' && empty($methodArgs['page_path']) && ! empty($scope['page_path'])) {
            $methodArgs['page_path'] = $scope['page_path'];
        }

        if (! $lockKey || ! $lockId) {
            return $this->finishEasyModeScope($conversation, $methodName, $methodArgs);
        }

        $isShow = str_contains($pageKey, '-show') || str_ends_with($pageKey, '-edit');
        $entity = preg_replace('/_id$/', '', (string) $lockKey);
        $parentCreates = [$entity.'_create'];
        if ($entity === 'survey') {
            $parentCreates[] = 'surveys_create';
        }
        if ($entity === 'contact') {
            $parentCreates[] = 'contact_add';
        }
        if ($isShow && in_array($methodName, $parentCreates, true)) {
            return [
                'success' => false,
                'error' => 'This easy mode session is locked to '.$lockKey.' '.$lockId.'. Do not create a new one.',
            ];
        }

        if (isset($methodArgs[$lockKey]) && (int) $methodArgs[$lockKey] !== $lockId) {
            return [
                'success' => false,
                'error' => 'This easy mode session is locked to '.$lockKey.' '.$lockId.'.',
            ];
        }

        $belongs = str_starts_with($methodName, $entity.'_')
            || str_starts_with($methodName, $entity.'s_')
            || array_key_exists($lockKey, $methodArgs);
        if ($belongs) {
            $methodArgs[$lockKey] = $lockId;
        }

        return $this->finishEasyModeScope($conversation, $methodName, $methodArgs);
    }

    /**
     * @param  array<string, mixed>  $methodArgs
     * @return array{arguments: array<string, mixed>}|array{confirm: array<string, mixed>}|array{error: string, success: bool}
     */
    private function finishEasyModeScope(Conversation $conversation, string $methodName, array $methodArgs): array
    {
        if (! $this->easyModeShouldHold($conversation, $methodName)) {
            return ['arguments' => $methodArgs];
        }

        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        $pending = is_array($easy['pending_delete'] ?? null) ? $easy['pending_delete'] : [];
        if (($pending['token'] ?? '') !== '') {
            return [
                'success' => false,
                'error' => 'A confirmation is already on screen. Wait for it. Do not call the tool again.',
            ];
        }
        if ($this->outboundAlreadyDone($conversation, $methodName)) {
            return [
                'success' => false,
                'error' => $methodName === 'call_start' || $methodName === 'contact_start_opt_in'
                    ? 'This call already started. Do not call this tool again.'
                    : 'That already finished. Do not call this tool again.',
            ];
        }

        $token = bin2hex(random_bytes(16));
        $easy['pending_delete'] = [
            'token' => $token,
            'tool' => $methodName,
            'arguments' => $methodArgs,
            'message_id' => null,
        ];
        $state['easy_mode'] = $easy;
        $conversation->path_state = $state;
        $conversation->save();

        return [
            'arguments' => $methodArgs,
            'confirm' => [
                'success' => false,
                'needs_delete_confirm' => true,
                'confirm_token' => $token,
                'message' => $this->easyModeHoldMessage($methodName),
            ],
        ];
    }

    private function easyModeShouldHold(Conversation $conversation, string $methodName): bool
    {
        if (! $this->conversationCanConfirm($conversation)) {
            return false;
        }
        if (preg_match('/_delete$/', $methodName)) {
            $state = is_array($conversation->path_state) ? $conversation->path_state : [];
            $scope = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];

            return ($scope['page'] ?? '') !== '';
        }

        return $this->easyModeOutboundTool($methodName);
    }

    private function conversationCanConfirm(Conversation $conversation): bool
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $scope = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];

        return ($scope['page'] ?? '') !== '' || ! empty($conversation->orchestrator_id);
    }

    private function easyModeOutboundTool(string $methodName): bool
    {
        return in_array($methodName, [
            'sms_send_admin', 'send_sms', 'sms_rich', 'sms_self', 'sms_user',
            'send_email', 'email_rich',
            'call_start', 'contact_start_opt_in',
            'openai_generate_image', 'openai_edit_image',
            'update_display',
        ], true);
    }

    private function easyModeHoldMessage(string $methodName): string
    {
        if (preg_match('/_delete$/', $methodName)) {
            return 'A delete confirmation is on screen. Wait for Delete or Cancel. Do not say it was deleted. Do not call this tool again.';
        }

        return 'A send confirmation is on screen. Wait for Send or Cancel. Do not say it was sent. Do not call this tool again.';
    }

    private function attachEasyModeDeleteMessage(Conversation $conversation, string $token, int $messageId): void
    {
        $conversation->refresh();
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        $pending = is_array($easy['pending_delete'] ?? null) ? $easy['pending_delete'] : [];
        if (($pending['token'] ?? '') !== $token) {
            return;
        }
        $pending['message_id'] = $messageId;
        $easy['pending_delete'] = $pending;
        $state['easy_mode'] = $easy;
        $conversation->path_state = $state;
        $conversation->save();
    }

    /**
     * Short factual answers that must not be invented or routed away.
     */
    public function directEasyReply(Conversation $conversation, User $user, string $text): ?string
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = ! empty($conversation->orchestrator_id) || ! empty($state['easy_mode']['page']);
        if (! $easy) {
            return null;
        }
        $line = strtolower(trim($text));
        $line = preg_replace('/[.!?]+$/u', '', $line) ?? $line;
        if (preg_match('/^what can you do\b/', $line)) {
            return 'I can open pages, manage contacts and groups, schedule appointments and meetings, work with surveys, documents, and page notes, send texts and emails after you confirm, place calls after you confirm, handle approvals, update live displays after you confirm, generate images after you confirm, and check which integrations are connected.';
        }
        if (app(AiJobService::class)->answerKind($text) === 'displays') {
            $names = app(\App\Services\DisplayService::class)->listForUser($user)->pluck('name')->filter()->values();
            if ($names->isEmpty()) {
                return 'You have no displays yet.';
            }
            $label = $names->count() === 1 ? 'one display' : $names->count().' displays';

            return 'You have '.$label.': '.$names->implode(', ').'.';
        }
        if (app(AiJobService::class)->answerKind($text) === 'integrations') {
            $rows = (new \App\Services\Executors\IntegrationBuilderExecutor($user))->integration_list([]);
            $names = collect($rows['data'] ?? [])->pluck('service')->filter()->values();
            if ($names->isEmpty()) {
                return 'No integrations are connected.';
            }

            return 'Connected integrations: '.$names->implode(', ').'.';
        }

        return null;
    }

    /**
     * A short yes or no in Easy mode chat presses the delete popup. Sends stay on the button.
     *
     * @return array{decision: string, result: mixed, navigate: ?string, message: ?array<string, mixed>, assistant_message: ?array<string, mixed>}|null
     */
    public function acceptPendingDeleteReply(Conversation $conversation, User $user, string $text): ?array
    {
        $decision = $this->deleteReplyDecision($text);
        if ($decision === null) {
            return null;
        }
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        $pending = is_array($easy['pending_delete'] ?? null) ? $easy['pending_delete'] : [];
        $tool = (string) ($pending['tool'] ?? '');
        $token = (string) ($pending['token'] ?? '');
        if ($token === '' || ! preg_match('/_delete$/', $tool)) {
            return null;
        }
        $outcome = $this->confirmEasyModeDelete($conversation, $user, $token, $decision);
        $result = is_array($outcome['result'] ?? null) ? $outcome['result'] : [];
        if ($decision === 'cancel') {
            $said = 'Cancelled. Nothing was deleted.';
        } elseif (! empty($result['success'])) {
            $said = 'Deleted.';
        } else {
            $said = (string) ($result['error'] ?? $result['message'] ?? 'That delete did not finish.');
        }
        $conversation->addMessage('assistant', $said);
        $outcome['token'] = $token;
        $outcome['said'] = $said;

        return $outcome;
    }

    private function deleteReplyDecision(string $text): ?string
    {
        $line = strtolower(trim($text));
        $line = preg_replace('/[.!?,]+$/u', '', $line) ?? $line;
        $line = preg_replace('/\s+/u', ' ', $line) ?? $line;
        $yes = [
            'yes', 'yes please', 'yes delete', 'yes delete it',
            'confirm', 'confirmed', 'delete', 'delete it', 'go ahead', 'do it',
        ];
        $no = ['no', 'nope', 'cancel', 'stop', 'dont', "don't", 'do not', 'never mind', 'nevermind'];
        if (in_array($line, $yes, true)) {
            return 'delete';
        }
        if (in_array($line, $no, true)) {
            return 'cancel';
        }

        return null;
    }

    /**
     * @return array{decision: string, result: mixed, navigate: ?string, message: ?array<string, mixed>}
     */
    public function confirmEasyModeDelete(Conversation $conversation, User $user, string $token, string $decision): array
    {
        if ((int) $conversation->user_id !== (int) $user->id) {
            throw new \RuntimeException('You cannot confirm this delete.');
        }
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        if (! $this->conversationCanConfirm($conversation)) {
            throw new \RuntimeException('This chat is not an Easy mode session.');
        }
        $pending = is_array($easy['pending_delete'] ?? null) ? $easy['pending_delete'] : [];
        $stored = (string) ($pending['token'] ?? '');
        if ($stored === '' || ! hash_equals($stored, $token)) {
            throw new \RuntimeException('That delete confirmation is no longer waiting.');
        }
        $tool = (string) ($pending['tool'] ?? '');
        if (! preg_match('/_delete$/', $tool) && ! $this->easyModeOutboundTool($tool)) {
            throw new \RuntimeException('That confirmation cannot be run.');
        }
        $args = is_array($pending['arguments'] ?? null) ? $pending['arguments'] : [];
        $messageId = (int) ($pending['message_id'] ?? 0);

        unset($easy['pending_delete']);
        $state['easy_mode'] = $easy;
        $conversation->path_state = $state;
        $conversation->save();

        if (! in_array($decision, ['delete', 'send', 'cancel'], true)) {
            throw new \RuntimeException('That confirmation cannot be run.');
        }
        if ($decision === 'cancel') {
            $data = [
                'success' => false,
                'cancelled' => true,
                'message' => 'Cancelled.',
            ];
        } else {
            $assistant = $conversation->assistant;
            try {
                $data = $this->dispatcher->execute($tool, $user, $args, $assistant, $conversation);
            } catch (\Throwable $e) {
                $data = ['success' => false, 'error' => $e->getMessage()];
            }
            if (! is_array($data)) {
                $data = ['success' => true, 'result' => $data];
            }
            $this->easyModeFollow($conversation, $tool, $data);
        }

        $message = $this->rewriteToolResult($conversation, $messageId, $tool, $args, is_array($data) ? $data : ['result' => $data]);
        $navigate = is_array($data) ? app(EasyModeService::class)->navigateFromTool($tool, $data) : null;
        $job = null;
        $assistantMessage = null;
        if ($decision !== 'cancel' && is_array($data) && ! empty($data['success']) && $this->easyModeOutboundTool($tool)) {
            try {
                $done = app(AiJobService::class)->completeStep($conversation->fresh(), $user, [
                    'note' => $tool.' confirmed',
                ]);
                $job = $done['data'] ?? null;
            } catch (\Throwable $e) {
                $job = null;
            }
            if (in_array($tool, ['call_start', 'contact_start_opt_in'], true)) {
                $saidId = $conversation->addMessage('assistant', 'The call is in progress.');
                $assistantMessage = $conversation->messages()->find($saidId)?->toArray();
            }
        }

        return [
            'decision' => $decision,
            'result' => $data,
            'navigate' => $navigate,
            'message' => $message,
            'job' => $job,
            'assistant_message' => $assistantMessage,
        ];
    }

    private function outboundAlreadyDone(Conversation $conversation, string $methodName): bool
    {
        if (! $this->easyModeOutboundTool($methodName)) {
            return false;
        }
        $lastUserId = (int) $conversation->messages()->where('role', 'user')->max('id');
        $rows = $conversation->messages()
            ->where('role', 'tool')
            ->when($lastUserId > 0, fn ($query) => $query->where('id', '>', $lastUserId))
            ->get();
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->content, true);
            if (! is_array($payload) || ($payload['name'] ?? '') !== $methodName) {
                continue;
            }
            $result = $payload['result'] ?? null;
            if (is_array($result) && ! empty($result['success'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function rewriteToolResult(Conversation $conversation, int $messageId, string $tool, array $args, array $data): ?array
    {
        $message = $messageId
            ? $conversation->messages()->where('id', $messageId)->where('role', 'tool')->first()
            : null;
        if (! $message) {
            return null;
        }
        $payload = json_decode((string) $message->content, true);
        if (! is_array($payload)) {
            $payload = ['name' => $tool, 'arguments' => $args];
        }
        $payload['result'] = $data;
        $message->content = json_encode($payload);
        $message->save();

        return $message->fresh()->toArray();
    }

    private function easyModeFollow(Conversation $conversation, string $methodName, $data): ?string
    {
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        if (empty($state['easy_mode']) || ! is_array($data) || empty($data['success'])) {
            return null;
        }
        $easy = app(EasyModeService::class);
        $easy->followCreate($conversation, $methodName, $data);

        return $easy->navigateFromTool($methodName, $data);
    }
}
