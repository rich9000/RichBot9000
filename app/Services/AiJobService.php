<?php

namespace App\Services;

use App\Models\AiJob;
use App\Models\AiJobStep;
use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\ToolApproval;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use App\Support\AiJobRunner;

class AiJobService
{
    public const META_TOOLS = [
        'job_create',
        'run_playbook',
        'job_status',
        'job_step_complete',
        'job_cancel',
    ];

    public function isMetaTool(?string $name): bool
    {
        return $name && in_array($name, self::META_TOOLS, true);
    }

    public function forConversation(Conversation $conversation): ?AiJob
    {
        if ($conversation->ai_job_id) {
            $job = $conversation->aiJob ?: AiJob::query()->with(['steps.assistant:id,name', 'playbook:id,name,slug'])->find($conversation->ai_job_id);
            if ($job) {
                return $job;
            }
        }

        return AiJob::query()
            ->where('conversation_id', $conversation->id)
            ->orderByDesc('id')
            ->with(['steps.assistant:id,name', 'playbook:id,name,slug'])
            ->first();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function create(Conversation $conversation, User $user, array $arguments): array
    {
        $goal = trim((string) ($arguments['goal'] ?? $arguments['request'] ?? ''));
        if ($goal === '') {
            return ['success' => false, 'error' => 'goal is required'];
        }

        $facts = $this->parseFacts($arguments['facts'] ?? []);
        $slug = trim((string) ($arguments['playbook'] ?? $arguments['playbook_slug'] ?? ''));
        $playbook = $this->plainOutboundGoal($goal)
            ? null
            : $this->matchPlaybook($goal, $slug !== '' ? $slug : null);

        if ($playbook && ($block = $this->missingRequired($playbook, $facts, $goal))) {
            return [
                'success' => true,
                'message' => $block,
                'data' => [
                    'continue' => false,
                    'waiting_user' => true,
                    'playbook' => $playbook->slug,
                ],
            ];
        }

        $existing = $this->forConversation($conversation);
        if ($existing && $existing->isOpen()) {
            app(PlaybookToolAccess::class)->release($existing);
            $existing->update(['status' => AiJob::STATUS_FAILED, 'result' => ['message' => 'Replaced by a new job.']]);
        }

        $job = AiJob::create([
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'ai_playbook_id' => $playbook?->id,
            'goal' => $goal,
            'facts' => $facts,
            'status' => AiJob::STATUS_PLANNING,
        ]);

        if ($playbook) {
            $this->copyPlaybookSteps($job, $playbook);
        } else {
            $this->writeFreeformSteps($job, $conversation, $user, $goal);
        }

        $this->attachToConversation($conversation, $job);
        $claimed = $this->claimNext($job, $conversation, $user);
        $job->refresh()->load(['steps.assistant:id,name', 'playbook:id,name,slug', 'currentStep']);

        $payload = $this->present($job);
        $payload['continue'] = $claimed && $job->status === AiJob::STATUS_RUNNING;
        if ($claimed) {
            $payload['assistant_id'] = $claimed['assistant_id'] ?? null;
            $payload['assistant_name'] = $claimed['assistant_name'] ?? null;
            $payload['navigate'] = $claimed['navigate'] ?? null;
            $payload['layout'] = $claimed['layout'] ?? null;
        }

        return [
            'success' => true,
            'message' => $playbook
                ? 'Started job from playbook '.$playbook->name.'.'
                : 'Started a job from the request.',
            'data' => $payload,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(Conversation $conversation): array
    {
        $job = $this->forConversation($conversation);
        if (! $job) {
            return ['success' => true, 'data' => null, 'message' => 'No job on this conversation.'];
        }

        return ['success' => true, 'data' => $this->present($job->load(['steps.assistant:id,name', 'playbook:id,name,slug']))];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function completeStep(Conversation $conversation, User $user, array $arguments): array
    {
        $job = $this->forConversation($conversation);
        if (! $job || ! $job->isOpen()) {
            return ['success' => false, 'error' => 'No active job.'];
        }
        $step = $this->activeStep($job);
        if (! $step) {
            return ['success' => false, 'error' => 'No running step.'];
        }
        if ($step->status === AiJobStep::STATUS_WAITING_APPROVAL) {
            return [
                'success' => false,
                'error' => 'This step is waiting for approval. Tell the caller it is queued. Call job_status to check it.',
            ];
        }
        $missing = is_array($step->result) ? ($step->result['missing_tools'] ?? null) : null;
        if (is_array($missing) && $missing !== []) {
            $guard = app(PlaybookToolAccess::class)->prepare($user, $job, $step);
            if (! ($guard['ok'] ?? false)) {
                return [
                    'success' => false,
                    'error' => 'Missing tools: '.implode(', ', $guard['missing']).'. This step has not started.',
                ];
            }
            $kept = is_array($step->result) ? $step->result : [];
            unset($kept['missing_tools']);
            $step->result = $kept;
            $step->status = AiJobStep::STATUS_RUNNING;
            $step->save();
            $job->update(['status' => AiJob::STATUS_RUNNING, 'current_step_id' => $step->id]);
            $this->injectBrief($conversation);

            return [
                'success' => true,
                'message' => 'Tools are available. Do this step, then call job_step_complete.',
                'data' => $this->present($job->fresh(['steps.assistant:id,name', 'playbook:id,name,slug', 'currentStep'])),
            ];
        }
        if ($this->sendStillWaiting($conversation, $job, $step)) {
            $state = is_array($conversation->path_state) ? $conversation->path_state : [];
            $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
            $pending = is_array($easy['pending_delete'] ?? null) ? $easy['pending_delete'] : [];
            $waiting = ($pending['token'] ?? '') !== '';

            return [
                'success' => false,
                'error' => $waiting
                    ? 'A confirmation is on screen. Wait for the user to press the button. Do not call job_step_complete, and do not say it was sent, until the tool result says success.'
                    : 'Call the send or call tool once. A confirmation will appear and nothing goes out until the user presses the button. Do not call job_step_complete until that tool result says success.',
            ];
        }

        $result = is_array($arguments['result'] ?? null) ? $arguments['result'] : [];
        foreach (['survey_id', 'campaign_id', 'contact_id'] as $key) {
            if (isset($arguments[$key])) {
                $result[$key] = (int) $arguments[$key];
            }
        }
        $this->mergeJobResult($job, $result);

        $step->status = AiJobStep::STATUS_DONE;
        $step->result = array_merge(is_array($step->result) ? $step->result : [], $result, [
            'note' => $arguments['note'] ?? $arguments['message'] ?? null,
        ]);
        $step->save();

        $claimed = $this->claimNext($job, $conversation, $user);
        $job->refresh()->load(['steps.assistant:id,name', 'playbook:id,name,slug', 'currentStep']);
        $payload = $this->present($job);
        $payload['continue'] = $claimed && $job->status === AiJob::STATUS_RUNNING;
        if ($claimed) {
            $payload['assistant_id'] = $claimed['assistant_id'] ?? null;
            $payload['assistant_name'] = $claimed['assistant_name'] ?? null;
            $payload['navigate'] = $claimed['navigate'] ?? null;
            $payload['layout'] = $claimed['layout'] ?? null;
        }

        return [
            'success' => true,
            'message' => $job->status === AiJob::STATUS_DONE ? 'Job complete.' : 'Step complete.',
            'data' => $payload,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(Conversation $conversation, User $user): array
    {
        $job = $this->forConversation($conversation);
        if (! $job) {
            return ['success' => false, 'error' => 'No job on this conversation.'];
        }
        if ((int) $job->user_id !== (int) $user->id && ! CatalogAccess::isCatalogAdmin($user)) {
            return ['success' => false, 'error' => 'Not allowed.'];
        }
        app(PlaybookToolAccess::class)->release($job);
        $job->update(['status' => AiJob::STATUS_FAILED, 'result' => array_merge($job->result ?? [], ['message' => 'Cancelled.'])]);
        $job->steps()->whereIn('status', [
            AiJobStep::STATUS_PENDING,
            AiJobStep::STATUS_RUNNING,
            AiJobStep::STATUS_WAITING_APPROVAL,
            AiJobStep::STATUS_WAITING_USER,
        ])->update(['status' => AiJobStep::STATUS_FAILED]);

        return ['success' => true, 'message' => 'Job cancelled.', 'data' => $this->present($job->fresh(['steps.assistant:id,name', 'playbook:id,name,slug']))];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $firedBy
     * @return array<string, mixed>
     */
    public function runPlaybook(User $user, array $arguments, ?Conversation $here = null, array $firedBy = []): array
    {
        $slug = trim((string) ($arguments['playbook'] ?? $arguments['playbook_slug'] ?? ''));
        $goal = trim((string) ($arguments['goal'] ?? ''));
        if ($slug === '' || $goal === '') {
            return ['success' => false, 'error' => 'playbook and goal are required'];
        }
        $playbook = AiPlaybook::query()->where('is_active', true)->where('slug', $slug)->with('steps')->first();
        if (! $playbook) {
            return ['success' => false, 'error' => 'Playbook not found.'];
        }

        $passedAssistant = $arguments['assistant_id'] ?? null;
        $assistantId = ($passedAssistant !== null && $passedAssistant !== '') ? (int) $passedAssistant : null;
        if ($assistantId) {
            $assistant = Assistant::find($assistantId);
            if (! $assistant) {
                return ['success' => false, 'error' => 'Assistant not found.'];
            }
            $conversation = Conversation::create([
                'title' => $playbook->name,
                'user_id' => $user->id,
                'type' => 'chat',
                'status' => 'active',
                'assistant_id' => $assistant->id,
                'model_id' => $assistant->model_id,
                'system_message' => $assistant->system_message,
            ]);
            $mode = 'async';
        } else {
            if (! $here) {
                return ['success' => false, 'error' => 'assistant_id is required'];
            }
            $conversation = $here;
            $assistantId = (int) $conversation->assistant_id;
            $mode = 'self';
        }

        $facts = $this->parseFacts($arguments['facts'] ?? []);
        if ($block = $this->missingRequired($playbook, $facts, $goal)) {
            return [
                'success' => true,
                'message' => $block,
                'data' => [
                    'continue' => false,
                    'waiting_user' => true,
                    'playbook' => $playbook->slug,
                ],
            ];
        }

        $existing = $this->forConversation($conversation);
        if ($existing && $existing->isOpen()) {
            app(PlaybookToolAccess::class)->release($existing);
            $existing->update(['status' => AiJob::STATUS_FAILED, 'result' => ['message' => 'Replaced by a new job.']]);
        }

        $fired = $firedBy !== [] ? $firedBy : ['kind' => 'user', 'id' => $user->id];
        $job = AiJob::create([
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'ai_playbook_id' => $playbook->id,
            'goal' => $goal,
            'facts' => $facts,
            'fired_by' => $fired,
            'status' => AiJob::STATUS_PLANNING,
        ]);
        $this->copyPlaybookSteps($job, $playbook, $assistantId > 0 ? $assistantId : null);
        $this->attachToConversation($conversation, $job);
        $this->claimNext($job, $conversation, $user);
        $conversation->unsetRelation('aiJob');
        $this->injectBrief($conversation->fresh());
        if ($mode === 'async') {
            $this->kickHeadless($conversation->fresh(), true);
        }
        $job = $job->fresh()->load(['steps.assistant:id,name', 'playbook:id,name,slug', 'currentStep']);

        $payload = $this->present($job);
        $payload['mode'] = $mode;
        $payload['job_id'] = $job->id;
        $payload['playbook_id'] = $playbook->id;
        $payload['conversation_id'] = $conversation->id;
        $payload['fired_by'] = $fired;
        $payload['brief'] = $this->currentBrief($conversation->fresh());

        return [
            'success' => true,
            'message' => 'Started '.$playbook->name.'.',
            'data' => $payload,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function statusForJob(User $user, int $jobId): array
    {
        $job = $this->findOwnedJob($user, $jobId);
        if (! $job instanceof AiJob) {
            return $job;
        }
        $data = $this->present($job);
        $data['job_id'] = $job->id;
        $data['playbook_id'] = $job->ai_playbook_id;
        $data['conversation_id'] = $job->conversation_id;
        $data['fired_by'] = $job->fired_by;

        return ['success' => true, 'data' => $data];
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelJob(User $user, int $jobId): array
    {
        $job = $this->findOwnedJob($user, $jobId);
        if (! $job instanceof AiJob) {
            return $job;
        }
        $conversation = Conversation::find($job->conversation_id);
        if (! $conversation) {
            return ['success' => false, 'error' => 'Conversation not found.'];
        }

        return $this->cancel($conversation, $user);
    }

    public function currentBrief(Conversation $conversation): string
    {
        $job = $this->forConversation($conversation);
        $step = $this->activeStep($job);
        if (! $step) {
            return '';
        }

        return trim($step->label.'. '.$step->brief);
    }

    public function isLiveCall(Conversation $conversation): bool
    {
        if ($conversation->type === 'call') {
            return true;
        }
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];

        return ! empty($state['twilio_call']) || ! empty($state['sip_call']);
    }

    /**
     * @return AiJob|array<string, mixed>
     */
    private function findOwnedJob(User $user, int $jobId): AiJob|array
    {
        $job = AiJob::query()->with(['steps.assistant:id,name', 'playbook:id,name,slug', 'currentStep'])->find($jobId);
        if (! $job) {
            return ['success' => false, 'error' => 'Job not found.'];
        }
        if ((int) $job->user_id !== (int) $user->id && ! CatalogAccess::isCatalogAdmin($user)) {
            return ['success' => false, 'error' => 'Not allowed.'];
        }

        return $job;
    }

    public function notePendingApproval(Conversation $conversation, int $approvalId, array $toolResult = []): void
    {
        $job = $this->forConversation($conversation);
        if (! $job || ! $job->isOpen()) {
            return;
        }
        $step = $this->activeStep($job);
        if (! $step) {
            return;
        }
        $step->status = AiJobStep::STATUS_WAITING_APPROVAL;
        $step->tool_approval_id = $approvalId;
        $step->result = array_merge(is_array($step->result) ? $step->result : [], ['pending_approval' => true, 'approval_id' => $approvalId]);
        $step->save();
        $job->update(['status' => AiJob::STATUS_WAITING_APPROVAL, 'current_step_id' => $step->id]);
    }

    /**
     * @param  array<string, mixed>|null  $toolResult
     */
    public function onApprovalResolved(ToolApproval $approval, bool $approved, $toolResult = null): void
    {
        $step = AiJobStep::query()->where('tool_approval_id', $approval->id)->first();
        if (! $step) {
            $step = AiJobStep::query()
                ->where('status', AiJobStep::STATUS_WAITING_APPROVAL)
                ->whereHas('job', fn ($q) => $q->where('conversation_id', $approval->conversation_id))
                ->orderByDesc('id')
                ->first();
        }
        if (! $step) {
            return;
        }
        $job = $step->job;
        if (! $job) {
            return;
        }

        if (! $approved) {
            if ($step->continuesOnFail()) {
                $step->status = AiJobStep::STATUS_FAILED;
                $step->result = array_merge(is_array($step->result) ? $step->result : [], ['rejected' => true]);
                $step->save();
                $conversation = Conversation::find($job->conversation_id);
                $user = $job->user;
                if ($conversation && $user) {
                    $this->claimNext($job, $conversation, $user);
                    $this->kickHeadless($conversation->fresh());
                }

                return;
            }
            $step->status = AiJobStep::STATUS_FAILED;
            $step->result = array_merge(is_array($step->result) ? $step->result : [], ['rejected' => true]);
            $step->save();
            $job->update(['status' => AiJob::STATUS_WAITING_USER, 'current_step_id' => $step->id]);

            return;
        }

        $ok = is_array($toolResult) ? ! empty($toolResult['success'] ?? true) && empty($toolResult['error']) : true;
        $merged = array_merge(is_array($step->result) ? $step->result : [], is_array($toolResult) ? $toolResult : ['result' => $toolResult]);
        if ($ok) {
            $step->status = AiJobStep::STATUS_DONE;
            $step->result = $merged;
            $step->save();
            $this->mergeJobResult($job, is_array($toolResult) ? $toolResult : []);
            $conversation = Conversation::find($job->conversation_id);
            $user = $job->user;
            if ($conversation && $user) {
                $this->claimNext($job, $conversation, $user);
                $this->kickHeadless($conversation->fresh());
            }
        } else {
            $step->status = AiJobStep::STATUS_FAILED;
            $step->result = $merged;
            $step->save();
            $job->update(['status' => AiJob::STATUS_WAITING_USER]);
        }
    }

    /**
     * Headless jobs have no open chat to send continue_job, so run their
     * next turn in the background. $mark flags a new async conversation.
     */
    private function kickHeadless(?Conversation $conversation, bool $mark = false): void
    {
        if (! $conversation) {
            return;
        }
        if ($mark) {
            AiJobRunner::markHeadless($conversation);
        }
        if (! AiJobRunner::isHeadless($conversation) || ! $this->wantsContinue($conversation)) {
            return;
        }
        AiJobRunner::kick($conversation);
    }

    public function wantsContinue(Conversation $conversation): bool
    {
        $job = $this->forConversation($conversation);
        if (! $job || $job->status !== AiJob::STATUS_RUNNING) {
            return false;
        }
        $step = $this->activeStep($job);

        return $step
            && $step->status === AiJobStep::STATUS_RUNNING
            && $step->isWork()
            && $step->assistant_id;
    }

    public function continueAssistant(Conversation $conversation): ?Assistant
    {
        $job = $this->forConversation($conversation);
        $step = $this->activeStep($job);
        if (! $step?->assistant_id || ! $step->isWork()) {
            return null;
        }

        return Assistant::find($step->assistant_id);
    }

    public function injectBrief(Conversation $conversation): void
    {
        $job = $this->forConversation($conversation);
        $step = $this->activeStep($job);
        if (! $job || ! $step) {
            return;
        }
        $key = 'job_brief_step_'.$step->id;
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        if (! empty($easy[$key])) {
            return;
        }
        $facts = json_encode($job->facts ?: (object) []);
        $tools = '';
        $playbookStep = $job->ai_playbook_id
            ? AiPlaybookStep::query()
                ->where('ai_playbook_id', $job->ai_playbook_id)
                ->where('position', $step->position)
                ->first()
            : null;
        if ($playbookStep && $playbookStep->suggested_tools) {
            $tools = ' Suggested tools: '.implode(', ', (array) $playbookStep->suggested_tools).'.';
        }
        $siblings = $job->steps
            ->filter(fn (AiJobStep $row) => (int) $row->wave === (int) $step->wave && (int) $row->id !== (int) $step->id && $row->isWork())
            ->pluck('label')
            ->filter()
            ->values();
        $waveNote = $siblings->isNotEmpty()
            ? ' This is one task in wave '.$step->wave.'. Other tasks in this wave (not yours): '.$siblings->implode('; ').'.'
            : '';
        if ($step->isGate()) {
            $body = 'Job '.$job->id.' is waiting on you. Gate: '.$step->label.'. '
                .trim((string) $step->brief)
                .' Facts: '.$facts
                .' When the user answers, call job_step_complete. Do not start department work yourself.';
        } else {
            $body = 'Job '.$job->id.'. Do only this step: '.$step->label.'. '
                .trim((string) $step->brief)
                .$waveNote
                .' Facts: '.$facts
                .$tools
                .' When done, call job_step_complete with result ids. Do not email or call unless this step says so. Do not add the whole contact directory.';
        }
        $conversation->addMessage('system', $body);
        $easy[$key] = true;
        $easy['ai_job_id'] = $job->id;
        $state['easy_mode'] = $easy;
        $state['ai_job_id'] = $job->id;
        $conversation->path_state = $state;
        $conversation->save();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function metaToolSchemas(Conversation $conversation, Assistant $assistant): array
    {
        $job = $this->forConversation($conversation);
        $orch = app(OrchestratorService::class)->forConversation($conversation);
        $isPrimary = $orch && $orch->isPrimaryAssistant($assistant);
        $hasJob = $job && $job->isOpen();

        $out = [];
        $out[] = $this->schema('run_playbook', 'Start a playbook. Leave assistant_id empty to do the steps yourself. Pass assistant_id to start it on that assistant, or your own id for a copy, then call job_status with the job_id.', [
            'type' => 'object',
            'properties' => [
                'playbook' => ['type' => 'string', 'description' => 'Playbook slug'],
                'goal' => ['type' => 'string', 'description' => 'What this run should do'],
                'facts' => ['type' => 'string', 'description' => 'JSON object of facts for this one item'],
                'assistant_id' => ['type' => 'integer', 'description' => 'Optional. Another assistant, or your own id for a copy.'],
            ],
            'required' => ['playbook', 'goal'],
            'additionalProperties' => false,
        ]);
        if ($isPrimary) {
            $out[] = $this->schema('job_create', 'Create a job (task list) from the user request and a playbook. Use this instead of doing department work. Pass goal and any facts (title, questions, contacts, channels). Use playbook survey_send only when they asked for a survey. A plain send-an-email or send-a-text request must omit the playbook.', [
                'type' => 'object',
                'properties' => [
                    'goal' => ['type' => 'string', 'description' => 'What the user wants done'],
                    'playbook' => ['type' => 'string', 'description' => 'Optional playbook slug, e.g. survey_send'],
                    'facts' => ['type' => 'string', 'description' => 'JSON object: title, questions, contacts [{name,email,phone}], channels [email,sms,phone], style casual or formal for calls'],
                ],
                'required' => ['goal'],
                'additionalProperties' => false,
            ]);
        }
        $out[] = $this->schema('job_status', 'Show a job and its steps. Pass job_id for a run you started on another session.', [
            'type' => 'object',
            'properties' => [
                'job_id' => ['type' => 'integer', 'description' => 'Job id from run_playbook'],
            ],
            'additionalProperties' => false,
        ]);
        $out[] = $this->schema('job_cancel', 'Cancel a job. Pass job_id when the run is on another session.', [
            'type' => 'object',
            'properties' => [
                'job_id' => ['type' => 'integer', 'description' => 'Job id to cancel'],
            ],
            'additionalProperties' => false,
        ]);
        if ($hasJob && (! $isPrimary || $job->status === AiJob::STATUS_WAITING_USER)) {
            $out[] = $this->schema('job_step_complete', 'Mark the current job step done and pass result ids (survey_id, campaign_id, contact_id). Use this for a gate after the user answers.', [
                'type' => 'object',
                'properties' => [
                    'note' => ['type' => 'string', 'description' => 'What was done'],
                    'survey_id' => ['type' => 'integer'],
                    'campaign_id' => ['type' => 'integer'],
                    'contact_id' => ['type' => 'integer'],
                    'result' => ['type' => 'string', 'description' => 'Optional JSON object of extra result fields'],
                ],
                'additionalProperties' => false,
            ]);
        }

        return $out;
    }

    public function present(?AiJob $job): ?array
    {
        if (! $job) {
            return null;
        }
        $job->loadMissing(['steps.assistant:id,name', 'playbook:id,name,slug', 'currentStep']);

        return [
            'id' => $job->id,
            'goal' => $job->goal,
            'status' => $job->status,
            'facts' => $job->facts ?: (object) [],
            'fired_by' => $job->fired_by ?: (object) [],
            'result' => $job->result,
            'playbook' => $job->playbook ? [
                'id' => $job->playbook->id,
                'name' => $job->playbook->name,
                'slug' => $job->playbook->slug,
            ] : null,
            'current_step_id' => $job->current_step_id,
            'steps' => $job->steps->map(fn (AiJobStep $step) => [
                'id' => $step->id,
                'position' => $step->position,
                'kind' => $step->kind ?: AiJobStep::KIND_DO,
                'wave' => (int) $step->wave,
                'on_fail' => $step->on_fail ?: AiJobStep::FAIL_STOP,
                'label' => $step->label,
                'brief' => $step->brief,
                'status' => $step->status,
                'assistant_id' => $step->assistant_id,
                'assistant_name' => $step->assistant?->name,
                'tool_approval_id' => $step->tool_approval_id,
            ])->values()->all(),
        ];
    }

    public function seedDefaults(): AiPlaybook
    {
        $surveys = Assistant::query()->where('name', 'Surveys')->first();
        $playbook = AiPlaybook::query()->firstOrNew(['slug' => 'survey_send']);
        $playbook->fill([
            'name' => 'Send a survey',
            'description' => 'Create a survey, add the asked questions, add only named contacts, then start email/SMS/phone. Does not add the whole directory.',
            // Survey-specific phrases only. Generic ones ("email them", "call them") pulled plain sends into this recipe.
            'match_hints' => ['survey', 'questionnaire', 'feedback form', 'what\'s for dinner', 'whats for dinner', 'send a survey', 'survey call', 'check-in call'],
            'slot_schema' => [
                'title' => 'string',
                'questions' => 'array',
                'contacts' => [['name' => 'string', 'email' => 'string', 'phone' => 'string']],
                'channels' => ['email', 'sms', 'phone'],
                'style' => ['casual', 'formal'],
            ],
            'is_system' => true,
            'is_active' => true,
        ]);
        $playbook->save();

        $briefs = [
            [
                'label' => 'Create the survey',
                'brief' => 'Create one survey from facts.title (and description if present). Do not add contacts yet. Call job_step_complete with survey_id.',
                'suggested_tools' => ['survey_create'],
            ],
            [
                'label' => 'Add the questions',
                'brief' => 'Add each item in facts.questions to this survey. Do not use all_directory_contacts. Call job_step_complete with survey_id.',
                'suggested_tools' => ['survey_question_create', 'survey_get'],
            ],
            [
                'label' => 'Add named contacts to a campaign',
                'brief' => 'Create or find only the people in facts.contacts (name, email, phone). Add them to a campaign for this survey. Never all_directory_contacts. Call job_step_complete with campaign_id and contact_id.',
                'suggested_tools' => ['survey_user_contacts_create', 'survey_campaign_create', 'survey_campaign_contacts_add'],
            ],
            [
                'label' => 'Start outreach',
                'brief' => 'Start the campaign with the requested channels in facts.channels (email, sms, and/or phone). For phone, pass style from facts.style: casual (default, a natural conversation that never mentions a survey) or formal (says it is a short survey and reads each question). If phone was asked for and facts.style is missing, use casual. This may queue for approval. Call job_step_complete after it is queued or sent.',
                'suggested_tools' => ['survey_campaign_start'],
            ],
        ];

        $playbook->steps()->delete();
        foreach ($briefs as $index => $row) {
            $playbook->steps()->create([
                'position' => $index,
                'kind' => AiPlaybookStep::KIND_DO,
                'wave' => $index,
                'label' => $row['label'],
                'assistant_id' => $surveys?->id,
                'brief' => $row['brief'],
                'suggested_tools' => $row['suggested_tools'],
                'on_fail' => AiPlaybookStep::FAIL_STOP,
            ]);
        }

        return $playbook->fresh('steps');
    }

    public function plainOutboundGoal(string $goal): bool
    {
        $g = strtolower($goal);
        if (preg_match('/\b(survey|questionnaire|campaign|feedback form)\b/', $g)) {
            return false;
        }
        if (preg_match('/\b(open|show|go to)\b/', $g) && ! preg_match('/\d{3}/', $g) && ! str_contains($g, '@')) {
            return false;
        }
        $email = (bool) preg_match('/\b(send_email|e-mail|email)\b/', $g);
        $text = (bool) preg_match('/\b(send_sms|sms|text)\b/', $g);
        if ($email && (str_contains($g, '@') || preg_match('/\bsend/', $g))) {
            return true;
        }
        if ($text && preg_match('/\bsend\b/', $g)) {
            return true;
        }
        if ($this->imageGoal($goal) || $this->displayChangeGoal($goal)) {
            return true;
        }

        return $this->isCallGoal($goal);
    }

    public function imageGoal(string $goal): bool
    {
        return (bool) preg_match('/\b(image|picture|photo|illustration)\b/i', $goal)
            && (bool) preg_match('/\b(generate|create|make|draw|paint)\b/i', $goal);
    }

    public function displayChangeGoal(string $goal): bool
    {
        $g = strtolower($goal);
        if (! preg_match('/\bdisplays?\b/', $g)) {
            return false;
        }
        if (preg_match('/\b(what|which|list|settings|open|show me)\b/', $g)) {
            return false;
        }

        return (bool) preg_match('/\b(change|background|update|color|colour|red|draw|put|set)\b/', $g);
    }

    public function answerKind(string $goal): ?string
    {
        $g = strtolower($goal);
        if (preg_match('/\b(what|which|list|how many)\b/', $g) && preg_match('/\bdisplays?\b/', $g)) {
            return 'displays';
        }
        if (preg_match('/\b(what|which|list|how many|connected)\b/', $g) && preg_match('/\bintegrations?\b/', $g)) {
            return 'integrations';
        }

        return null;
    }

    public function isCallGoal(string $goal): bool
    {
        return (bool) preg_match('/\b(call|phone)\b/i', $goal) && (bool) preg_match('/\d{3}/', $goal);
    }

    public function matchPlaybook(string $goal, ?string $slug = null): ?AiPlaybook
    {
        $query = AiPlaybook::query()->where('is_active', true)->with('steps');
        if ($slug) {
            $row = (clone $query)->where('slug', $slug)->first();
            if ($row) {
                return $row;
            }
        }
        $needle = strtolower($goal);
        $best = null;
        $bestHits = 0;
        foreach ($query->get() as $playbook) {
            $hits = 0;
            foreach ((array) $playbook->match_hints as $hint) {
                $hint = strtolower(trim((string) $hint));
                if ($hint !== '' && str_contains($needle, $hint)) {
                    $hits++;
                }
            }
            if ($hits > $bestHits) {
                $bestHits = $hits;
                $best = $playbook;
            }
        }

        return $bestHits > 0 ? $best : null;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function schema(string $name, string $description, array $parameters): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => $parameters,
            ],
        ];
    }

    /**
     * @param  mixed  $raw
     * @return array<string, mixed>
     */
    private function parseFacts($raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($raw)) {
            return [];
        }
        $facts = $raw;
        if (isset($facts['questions']) && is_string($facts['questions'])) {
            $facts['questions'] = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $facts['questions']) ?: [])));
        }
        if (isset($facts['channels']) && is_string($facts['channels'])) {
            $facts['channels'] = array_values(array_filter(array_map('trim', explode(',', $facts['channels']))));
        }
        if (isset($facts['contacts']) && is_string($facts['contacts'])) {
            $decoded = json_decode($facts['contacts'], true);
            $facts['contacts'] = is_array($decoded) ? $decoded : [];
        }

        return $facts;
    }

    private function missingRequired(AiPlaybook $playbook, array $facts, string $goal): ?string
    {
        if ($playbook->slug !== 'survey_send') {
            return null;
        }
        $channels = array_map('strtolower', (array) ($facts['channels'] ?? []));
        $wantsCall = in_array('phone', $channels, true) || str_contains(strtolower($goal), 'call');
        $contacts = (array) ($facts['contacts'] ?? []);
        $hasPhone = false;
        foreach ($contacts as $contact) {
            if (is_array($contact) && trim((string) ($contact['phone'] ?? '')) !== '') {
                $hasPhone = true;
                break;
            }
        }
        if ($wantsCall && ! $hasPhone) {
            return 'This playbook needs a phone number to call. Ask for the number, then call job_create again.';
        }

        return null;
    }

    private function copyPlaybookSteps(AiJob $job, AiPlaybook $playbook, ?int $lockAssistantId = null): void
    {
        $rows = $playbook->steps->values();
        foreach ($rows as $index => $row) {
            $prev = $index > 0 ? $rows->get($index - 1) : null;
            $meta = $this->stepMeta([
                'kind' => $row->kind,
                'wave' => $row->wave,
                'on_fail' => $row->on_fail,
            ], $index, $prev ? (int) $prev->wave : null);
            $job->steps()->create([
                'position' => $row->position ?? $index,
                'kind' => $meta['kind'],
                'wave' => $meta['wave'],
                'label' => $row->label,
                'assistant_id' => $lockAssistantId ?: $row->assistant_id,
                'brief' => $row->brief,
                'on_fail' => $meta['on_fail'],
                'status' => AiJobStep::STATUS_PENDING,
            ]);
        }
    }

    private function writeFreeformSteps(AiJob $job, Conversation $conversation, User $user, string $goal): void
    {
        $orch = app(OrchestratorService::class)->forConversation($conversation);
        $departments = $orch ? app(OrchestratorService::class)->departmentsFor($orch, $user) : collect();
        $sendAssistant = $this->outboundAssistantId($goal);
        $match = $sendAssistant ? null : $departments->first(function ($dept) use ($goal) {
            $blob = strtolower(($dept['name'] ?? '').' '.($dept['handles'] ?? ''));
            foreach (preg_split('/\W+/', strtolower($goal)) ?: [] as $word) {
                if (strlen($word) > 4 && str_contains($blob, $word)) {
                    return true;
                }
            }

            return false;
        });
        $assistantId = $sendAssistant ?? $match['id'] ?? $departments->first()['id'] ?? $conversation->assistant_id;
        $brief = 'Do this request for the acting user. Use your tools. When done, call job_step_complete.';
        if ($sendAssistant && $this->isCallGoal($goal)) {
            $brief = 'This places one phone call. Call call_start once with the phone number and what to say. A confirmation appears and the call does not start until the user presses Call. Do not call job_step_complete, and do not say the call started, until that tool result says success. If that tool result already says success, do not call call_start again.';
        } elseif ($sendAssistant && $this->imageGoal($goal)) {
            $brief = 'Generate the image they asked for. Call openai_generate_image once with their prompt. A confirmation appears and nothing is generated until they press Generate. Do not say the image exists until that tool result says success. Then call job_step_complete.';
        } elseif ($sendAssistant && $this->displayChangeGoal($goal)) {
            $brief = 'Change the display they named, or main. Call update_display once with the display_name and the new HTML. A confirmation appears and the screen does not change until they press Update. Do not say it changed until that tool result says success.';
        } elseif ($sendAssistant && $this->answerKind($goal) === 'displays') {
            $brief = 'Call list_displays and answer in one or two sentences with the display names. If there are none, say so. You may open the Displays page after you answer. Do not say you routed them without answering.';
        } elseif ($sendAssistant && $this->answerKind($goal) === 'integrations') {
            $brief = 'Call integration_list and answer in one or two sentences with the connected service names. If there are none, say so. You may open the Integrations page after you answer. Do not say you routed them without answering.';
        } elseif ($sendAssistant) {
            $brief = 'This sends a text or email. Call sms_send_admin or send_email once with the recipient and the exact body. A confirmation appears and nothing goes out until the user presses Send. Do not call job_step_complete, and do not say it was sent, until that tool result says success.';
        }
        $job->steps()->create([
            'position' => 0,
            'kind' => AiJobStep::KIND_DO,
            'wave' => 0,
            'label' => 'Handle: '.$goal,
            'assistant_id' => $assistantId,
            'brief' => $brief,
            'on_fail' => AiJobStep::FAIL_STOP,
            'status' => AiJobStep::STATUS_PENDING,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claimNext(AiJob $job, Conversation $conversation, User $user): ?array
    {
        for ($i = 0; $i < 20; $i++) {
            $job->unsetRelation('steps');
            $job->load('steps');
            $this->autoCompleteJoins($job);
            $job->unsetRelation('steps');
            $job->load('steps');

            $needsTools = $job->steps->first(function (AiJobStep $step) {
                return $step->status === AiJobStep::STATUS_WAITING_USER
                    && is_array($step->result)
                    && ! empty($step->result['missing_tools']);
            });
            if ($needsTools) {
                $job->update(['status' => AiJob::STATUS_WAITING_USER, 'current_step_id' => $needsTools->id]);

                return null;
            }

            $blocked = $job->steps->first(fn (AiJobStep $step) => $step->status === AiJobStep::STATUS_FAILED && ! $step->continuesOnFail());
            if ($blocked && $job->steps->every(fn (AiJobStep $step) => $step->status !== AiJobStep::STATUS_PENDING && $step->status !== AiJobStep::STATUS_RUNNING)) {
                $job->update(['status' => AiJob::STATUS_WAITING_USER, 'current_step_id' => $blocked->id]);

                return null;
            }

            $running = $job->steps->first(fn (AiJobStep $step) => $step->status === AiJobStep::STATUS_RUNNING);
            if ($running && $running->isWork()) {
                return $this->activateWork($job, $running, $conversation, $user);
            }

            $next = $job->steps
                ->filter(fn (AiJobStep $step) => $step->status === AiJobStep::STATUS_PENDING)
                ->sortBy([
                    ['wave', 'asc'],
                    ['position', 'asc'],
                ])
                ->first();
            if (! $next) {
                $open = $job->steps->first(fn (AiJobStep $step) => in_array($step->status, [
                    AiJobStep::STATUS_RUNNING,
                    AiJobStep::STATUS_WAITING_APPROVAL,
                    AiJobStep::STATUS_WAITING_USER,
                ], true));
                if (! $open) {
                    $job->update(['status' => AiJob::STATUS_DONE, 'current_step_id' => $job->current_step_id]);
                    app(PlaybookToolAccess::class)->release($job);
                }

                return null;
            }

            if ($this->priorWaveBlocked($job, (int) $next->wave)) {
                $job->update(['status' => AiJob::STATUS_WAITING_USER, 'current_step_id' => $next->id]);

                return null;
            }

            if ($next->isJoin()) {
                $next->status = AiJobStep::STATUS_DONE;
                $next->result = array_merge(is_array($next->result) ? $next->result : [], ['joined' => $job->result]);
                $next->save();

                continue;
            }

            if ($next->isGate()) {
                $next->status = AiJobStep::STATUS_WAITING_USER;
                $next->save();
                $job->update(['status' => AiJob::STATUS_WAITING_USER, 'current_step_id' => $next->id]);
                $orch = app(OrchestratorService::class);
                if ($orch->forConversation($conversation)) {
                    $orch->returnHome($conversation, $user);
                }
                $conversation->unsetRelation('aiJob');
                $this->injectBrief($conversation);

                return null;
            }

            return $this->activateWork($job, $next, $conversation, $user);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function activateWork(AiJob $job, AiJobStep $next, Conversation $conversation, User $user): array
    {
        if ($next->status !== AiJobStep::STATUS_RUNNING) {
            $guard = app(PlaybookToolAccess::class)->prepare($user, $job, $next);
            if (! ($guard['ok'] ?? false)) {
                $next->status = AiJobStep::STATUS_WAITING_USER;
                $next->result = array_merge(is_array($next->result) ? $next->result : [], [
                    'missing_tools' => $guard['missing'],
                ]);
                $next->save();
                $job->update(['status' => AiJob::STATUS_WAITING_USER, 'current_step_id' => $next->id]);
                $conversation->addMessage('system', 'This step cannot start. Missing tools: '.implode(', ', $guard['missing']).'. Tell the person. Do not call job_step_complete until those tools are on the assistant.');

                return ['blocked' => true, 'missing' => $guard['missing']];
            }
            $next->status = AiJobStep::STATUS_RUNNING;
            $next->save();
        }
        $job->update(['status' => AiJob::STATUS_RUNNING, 'current_step_id' => $next->id]);

        $routed = null;
        if ($next->assistant_id && (int) $conversation->assistant_id !== (int) $next->assistant_id) {
            $orch = app(OrchestratorService::class);
            if ($orch->forConversation($conversation) && $orch->mayRouteTo($orch->forConversation($conversation), $user, (int) $next->assistant_id)) {
                $routed = $orch->route($conversation, $user, (int) $next->assistant_id);
            } else {
                $assistant = Assistant::find($next->assistant_id);
                if ($assistant) {
                    $conversation->assistant_id = $assistant->id;
                    $conversation->save();
                    $routed = [
                        'success' => true,
                        'data' => [
                            'assistant_id' => $assistant->id,
                            'assistant_name' => $assistant->name,
                        ],
                    ];
                }
            }
        }
        $assistant = Assistant::find($next->assistant_id);
        $this->parkCallSend($conversation, $job->fresh());

        return [
            'assistant_id' => $assistant?->id,
            'assistant_name' => $assistant?->name,
            'navigate' => $routed['data']['navigate'] ?? null,
            'layout' => $routed['data']['layout'] ?? null,
        ];
    }

    private function autoCompleteJoins(AiJob $job): void
    {
        foreach ($job->steps as $step) {
            if (! $step->isJoin() || $step->status !== AiJobStep::STATUS_PENDING) {
                continue;
            }
            $prior = $job->steps->filter(fn (AiJobStep $row) => (int) $row->wave < (int) $step->wave);
            if ($prior->isEmpty()) {
                $step->status = AiJobStep::STATUS_DONE;
                $step->save();

                continue;
            }
            if ($prior->every(fn (AiJobStep $row) => $row->isTerminal())) {
                $step->status = AiJobStep::STATUS_DONE;
                $step->result = array_merge(is_array($step->result) ? $step->result : [], ['joined' => $job->result]);
                $step->save();
            }
        }
    }

    private function priorWaveBlocked(AiJob $job, int $wave): bool
    {
        return $job->steps->contains(function (AiJobStep $step) use ($wave) {
            return (int) $step->wave < $wave
                && $step->status === AiJobStep::STATUS_FAILED
                && ! $step->continuesOnFail();
        });
    }

    private function activeStep(?AiJob $job): ?AiJobStep
    {
        if (! $job) {
            return null;
        }
        $job->loadMissing(['steps', 'currentStep']);
        if ($job->currentStep && in_array($job->currentStep->status, [
            AiJobStep::STATUS_RUNNING,
            AiJobStep::STATUS_WAITING_APPROVAL,
            AiJobStep::STATUS_WAITING_USER,
        ], true)) {
            return $job->currentStep;
        }

        return $job->steps->first(fn (AiJobStep $step) => in_array($step->status, [
            AiJobStep::STATUS_RUNNING,
            AiJobStep::STATUS_WAITING_APPROVAL,
            AiJobStep::STATUS_WAITING_USER,
        ], true));
    }

    private function normalizeKind($value, $wave, int $index): string
    {
        $kind = strtolower(trim((string) $value));
        if (in_array($kind, [AiJobStep::KIND_DO, AiJobStep::KIND_WAVE, AiJobStep::KIND_GATE, AiJobStep::KIND_JOIN], true)) {
            return $kind;
        }

        return AiJobStep::KIND_DO;
    }

    private function normalizeOnFail($value): string
    {
        $onFail = strtolower(trim((string) $value));

        return $onFail === AiJobStep::FAIL_CONTINUE ? AiJobStep::FAIL_CONTINUE : AiJobStep::FAIL_STOP;
    }

    /**
     * @return array<string, mixed>
     */
    public function stepMeta(array $item, int $index, ?int $previousWave = null): array
    {
        $kind = $this->normalizeKind($item['kind'] ?? null, $item['wave'] ?? null, $index);
        $wave = array_key_exists('wave', $item) ? (int) $item['wave'] : $index;
        if ($kind === AiJobStep::KIND_WAVE && ! array_key_exists('wave', $item) && $previousWave !== null) {
            $wave = $previousWave;
        }

        return [
            'kind' => $kind,
            'wave' => max(0, $wave),
            'on_fail' => $this->normalizeOnFail($item['on_fail'] ?? null),
        ];
    }

    private function attachToConversation(Conversation $conversation, AiJob $job): void
    {
        $conversation->ai_job_id = $job->id;
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $state['ai_job_id'] = $job->id;
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        $easy['ai_job_id'] = $job->id;
        $state['easy_mode'] = $easy;
        $conversation->path_state = $state;
        $conversation->save();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function mergeJobResult(AiJob $job, array $result): void
    {
        $current = is_array($job->result) ? $job->result : [];
        foreach (['survey_id', 'campaign_id', 'contact_id'] as $key) {
            $value = $result[$key] ?? ($result['data'][$key] ?? null);
            if ($value) {
                $current[$key] = (int) $value;
            }
        }
        if (isset($result['data']) && is_array($result['data'])) {
            foreach (['survey_id', 'campaign_id', 'contact_id', 'id'] as $key) {
                if (! empty($result['data'][$key]) && ! isset($current[$key === 'id' ? 'survey_id' : $key])) {
                    if ($key === 'id') {
                        $current['last_id'] = (int) $result['data']['id'];
                    } else {
                        $current[$key] = (int) $result['data'][$key];
                    }
                }
            }
        }
        $job->result = $current;
        $job->save();
    }

    public function outboundAssistantId(string $goal): ?int
    {
        if ($this->imageGoal($goal)) {
            return $this->ensureOutboundTools('Images', ['openai_generate_image']);
        }
        if ($this->displayChangeGoal($goal) || $this->answerKind($goal) === 'displays') {
            return $this->ensureOutboundTools('Displays', ['update_display', 'get_display', 'list_displays']);
        }
        if ($this->answerKind($goal) === 'integrations') {
            return $this->ensureOutboundTools('Integrations', ['integration_list']);
        }
        if ($this->isCallGoal($goal) && ! preg_match('/\b(text|sms|send_sms|send_email|email|e-mail)\b/i', $goal)) {
            return $this->ensureOutboundTools('Call', ['call_start', 'call_options']);
        }
        if (! preg_match('/\b(text|sms|send_sms|send_email|email|e-mail)\b/i', $goal)) {
            return null;
        }

        return $this->ensureOutboundTools('SMS', ['sms_list', 'sms_send_admin', 'send_email']);
    }

    /**
     * @param  array<int, string>  $toolNames
     */
    private function ensureOutboundTools(string $assistantName, array $toolNames): ?int
    {
        $assistant = Assistant::query()->where('name', $assistantName)->first();
        if (! $assistant) {
            return null;
        }
        $needed = \App\Models\Tool::query()->whereIn('name', $toolNames)->pluck('id', 'name');
        if ($needed->isNotEmpty()) {
            $have = $assistant->tools()->pluck('tools.id');
            $missing = $needed->diff($have);
            if ($missing->isNotEmpty()) {
                $assistant->tools()->syncWithoutDetaching($missing->all());
            }
        }

        return (int) $assistant->id;
    }

    private function parkCallSend(Conversation $conversation, AiJob $job): void
    {
        if (! $this->isLiveCall($conversation)) {
            return;
        }
        $step = $this->activeStep($job);
        if (! $step || ! $step->isWork() || $step->status !== AiJobStep::STATUS_RUNNING) {
            return;
        }
        $blob = $job->goal.' '.$step->label.' '.$step->brief;
        if (! $this->plainOutboundGoal($blob)) {
            return;
        }
        $step->status = AiJobStep::STATUS_WAITING_APPROVAL;
        $step->result = array_merge(is_array($step->result) ? $step->result : [], [
            'pending_approval' => true,
            'call' => true,
        ]);
        $step->save();
        $job->update(['status' => AiJob::STATUS_WAITING_APPROVAL, 'current_step_id' => $step->id]);
    }

    private function sendStillWaiting(Conversation $conversation, AiJob $job, AiJobStep $step): bool
    {
        if ($this->isLiveCall($conversation)) {
            return false;
        }
        $blob = $job->goal.' '.$step->label.' '.$step->brief;
        if (! $this->plainOutboundGoal($blob)) {
            return false;
        }
        $names = ['sms_send_admin', 'send_sms', 'sms_rich', 'sms_self', 'sms_user', 'send_email', 'email_rich', 'call_start', 'contact_start_opt_in', 'openai_generate_image', 'openai_edit_image', 'update_display'];
        $rows = $conversation->messages()->where('role', 'tool')->where('created_at', '>=', $step->created_at ?? $step->updated_at)->get();
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->content, true);
            if (! is_array($payload) || ! in_array($payload['name'] ?? '', $names, true)) {
                continue;
            }
            $result = $payload['result'] ?? null;
            if (is_array($result) && ! empty($result['success'])) {
                return false;
            }
        }

        return true;
    }
}
