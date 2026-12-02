<?php

namespace App\Services\Tools;

use App\Models\Appointment;
use App\Models\Assistant;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\Meeting;
use App\Models\Survey;
use App\Models\SurveyCampaign;
use App\Models\Tool;
use App\Models\ToolApproval;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ToolApprovalService
{
    public const META_TOOLS = [
        'approval_list',
        'approval_check',
        'approval_approve',
        'approval_reject',
        'orchestrator_list_departments',
        'orchestrator_route_to',
        'orchestrator_return_home',
        'orchestrator_show_page',
        'job_create',
        'job_status',
        'job_step_complete',
        'job_cancel',
    ];

    public function isMetaTool(?string $name): bool
    {
        return $name && in_array($name, self::META_TOOLS, true);
    }

    public function needsApproval(?Tool $tool, ?Assistant $assistant): bool
    {
        if (! $tool || $this->isMetaTool($tool->name) || $this->isMetaTool($tool->executor_method)) {
            return false;
        }

        if ($assistant && $tool->id) {
            $pivot = DB::table('assistant_tool')
                ->where('assistant_id', $assistant->id)
                ->where('tool_id', $tool->id)
                ->first();
            if (! $pivot) {
                return false;
            }
            if ($pivot->requires_approval !== null) {
                return (bool) $pivot->requires_approval;
            }
        }

        return (bool) $tool->requires_approval;
    }

    public function assistantMayManage(?Assistant $assistant, ToolApproval $row): bool
    {
        if (! $assistant) {
            return false;
        }
        if ((int) $row->assistant_id !== (int) $assistant->id) {
            return false;
        }
        $tool = $row->tool ?: ($row->tool_id ? Tool::query()->find($row->tool_id) : null);

        return $this->needsApproval($tool, $assistant);
    }

    public function queue(
        Tool $tool,
        array $arguments,
        ?User $user,
        ?Assistant $assistant,
        $conversation,
        ?string $pathStateKey = null
    ): array {
        $row = ToolApproval::create([
            'user_id' => $user?->id,
            'conversation_id' => $conversation->id ?? (is_string($conversation) ? $conversation : null),
            'assistant_id' => $assistant?->id,
            'tool_id' => $tool->id,
            'tool_name' => $tool->name,
            'arguments' => $arguments,
            'path_state_key' => $pathStateKey,
            'status' => 'pending',
        ]);

        return $this->pendingPayload($row, 'Queued for approval. Approve it in this chat, or in the app queue.');
    }

    public function listFor(?User $user, $conversation = null, bool $conversationOnly = false, ?Assistant $assistant = null): array
    {
        $query = $this->visibleQuery($user)->with(['tool', 'assistant'])->orderByDesc('id');
        if ($conversationOnly && ($conversation->id ?? $conversation)) {
            $query->where('conversation_id', $conversation->id ?? $conversation);
        }
        if ($assistant) {
            $query->where('assistant_id', $assistant->id);
        }

        return $query->limit(25)->get()
            ->filter(fn (ToolApproval $row) => ! $assistant || $this->assistantMayManage($assistant, $row))
            ->map(fn (ToolApproval $row) => $this->summary($row))
            ->values()
            ->all();
    }

    public function check(?User $user, $conversation, ?int $approvalId, ?Assistant $assistant = null): array
    {
        $row = $this->findTarget($user, $conversation, $approvalId, false, $assistant);
        if (! $row) {
            return ['success' => true, 'pending_approval' => false, 'message' => $this->cannotManageMessage($assistant)];
        }

        if ($row->status === 'pending') {
            return $this->pendingPayload($row, 'Still waiting for approval.');
        }

        return [
            'success' => $row->status === 'approved',
            'pending_approval' => false,
            'status' => $row->status,
            'approval_id' => $row->id,
            'tool' => $row->tool_name,
            'arguments' => $row->arguments,
            'result' => $row->result,
            'message' => $row->status === 'approved'
                ? 'Approved. The tool has already run; results are in path state.'
                : 'This approval was rejected.'.($row->reject_reason ? ' '.$row->reject_reason : ''),
        ];
    }

    public function approve(?User $user, $conversation, ?int $approvalId, ToolDispatcher $dispatcher, ?Assistant $assistant = null): array
    {
        $row = $this->findTarget($user, $conversation, $approvalId, true, $assistant);
        if (! $row) {
            return ['success' => false, 'message' => $this->cannotManageMessage($assistant)];
        }
        if ($row->status !== 'pending') {
            return [
                'success' => $row->status === 'approved',
                'status' => $row->status,
                'approval_id' => $row->id,
                'result' => $row->result,
                'message' => 'This item was already '.$row->status.'.',
            ];
        }

        $owner = $row->user ?: $user;
        $assistant = $row->assistant;
        $conv = $row->conversation ?: $conversation;
        $method = $row->tool?->executor_method ?: $row->tool_name;

        $result = $dispatcher->execute(
            $method,
            $owner,
            is_array($row->arguments) ? $row->arguments : [],
            $assistant,
            $conv,
            null,
            false,
            true
        );

        $row->status = 'approved';
        $row->result = is_array($result) ? $result : ['result' => $result];
        $row->resolved_by = $user?->id;
        $row->resolved_at = now();
        $row->save();

        $this->writePathState($row, $row->result);

        app(\App\Services\AiJobService::class)->onApprovalResolved($row, true, $row->result);

        $job = null;
        if ($row->conversation_id) {
            $conv = Conversation::find($row->conversation_id);
            $job = $conv ? app(\App\Services\AiJobService::class)->present(app(\App\Services\AiJobService::class)->forConversation($conv)) : null;
        }

        return [
            'success' => true,
            'pending_approval' => false,
            'status' => 'approved',
            'approval_id' => $row->id,
            'tool' => $row->tool_name,
            'result' => $row->result,
            'message' => 'Approved and executed '.$row->tool_name.'.',
            'continue_job' => $job && ($job['status'] ?? '') === 'running',
            'ai_job' => $job,
        ];
    }

    public function reject(?User $user, $conversation, ?int $approvalId, ?string $reason = null, ?Assistant $assistant = null): array
    {
        $row = $this->findTarget($user, $conversation, $approvalId, true, $assistant);
        if (! $row) {
            return ['success' => false, 'message' => $this->cannotManageMessage($assistant)];
        }
        if ($row->status !== 'pending') {
            return [
                'success' => false,
                'status' => $row->status,
                'approval_id' => $row->id,
                'message' => 'This item was already '.$row->status.'.',
            ];
        }

        $row->status = 'rejected';
        $row->reject_reason = $reason;
        $row->resolved_by = $user?->id;
        $row->resolved_at = now();
        $row->result = ['success' => false, 'status' => 'rejected', 'message' => $reason ?: 'Rejected.'];
        $row->save();

        $this->writePathState($row, $row->result);

        app(\App\Services\AiJobService::class)->onApprovalResolved($row, false, $row->result);

        $job = null;
        if ($row->conversation_id) {
            $conv = Conversation::find($row->conversation_id);
            $job = $conv ? app(\App\Services\AiJobService::class)->present(app(\App\Services\AiJobService::class)->forConversation($conv)) : null;
        }

        return [
            'success' => true,
            'pending_approval' => false,
            'status' => 'rejected',
            'approval_id' => $row->id,
            'tool' => $row->tool_name,
            'message' => 'Rejected '.$row->tool_name.'.',
            'continue_job' => false,
            'ai_job' => $job,
        ];
    }

    public function pendingCount(?User $user): int
    {
        $this->retireMissingTargets($user);

        return $this->visibleQuery($user)->pending()->count();
    }

    public function retireMissingTargets(?User $user): void
    {
        $rows = $this->visibleQuery($user)->pending()->get();
        foreach ($rows as $row) {
            if (! $this->targetMissing($row)) {
                continue;
            }
            $row->status = 'obsolete';
            $row->reject_reason = 'The record this approval would change no longer exists.';
            $row->resolved_at = now();
            $row->save();
        }
    }

    private function targetMissing(ToolApproval $row): bool
    {
        $args = is_array($row->arguments) ? $row->arguments : [];
        $checks = [
            'campaign_id' => SurveyCampaign::class,
            'survey_id' => Survey::class,
            'contact_id' => Contact::class,
            'appointment_id' => Appointment::class,
            'meeting_id' => Meeting::class,
            'document_id' => Document::class,
        ];
        foreach ($checks as $key => $class) {
            if (! array_key_exists($key, $args) || $args[$key] === '' || $args[$key] === null) {
                continue;
            }
            if (! $class::query()->whereKey($args[$key])->exists()) {
                return true;
            }
        }

        return false;
    }

    public function latestPending(?User $user): ?array
    {
        $row = $this->visibleQuery($user)->pending()->with(['tool', 'assistant'])->orderByDesc('id')->first();

        return $row ? $this->summary($row) : null;
    }

    public function summary(ToolApproval $row): array
    {
        return [
            'id' => $row->id,
            'status' => $row->status,
            'tool_name' => $row->tool_name,
            'tool_description' => $row->tool?->description,
            'arguments' => $row->arguments,
            'path_state_key' => $row->path_state_key,
            'conversation_id' => $row->conversation_id,
            'assistant_id' => $row->assistant_id,
            'assistant_name' => $row->assistant?->name,
            'user_id' => $row->user_id,
            'user_name' => $row->user?->name,
            'approve_url' => url('/app/approvals'),
            'created_at' => optional($row->created_at)->toIso8601String(),
            'resolved_at' => optional($row->resolved_at)->toIso8601String(),
            'resolver_name' => $row->resolver?->name,
            'result' => $row->result,
            'reject_reason' => $row->reject_reason,
        ];
    }

    public function setPathStateKey(int $approvalId, string $key): void
    {
        ToolApproval::query()->where('id', $approvalId)->update(['path_state_key' => $key]);
    }

    private function pendingPayload(ToolApproval $row, string $message): array
    {
        return [
            'success' => true,
            'pending_approval' => true,
            'status' => 'pending',
            'approval_id' => $row->id,
            'tool' => $row->tool_name,
            'arguments' => $row->arguments,
            'message' => $message.' Approval id '.$row->id.'.',
        ];
    }

    private function findTarget(?User $user, $conversation, ?int $approvalId, bool $pendingOnly = false, ?Assistant $assistant = null): ?ToolApproval
    {
        $query = $this->visibleQuery($user)->with(['tool', 'assistant']);
        if ($pendingOnly) {
            $query->pending();
        }
        if ($assistant) {
            $query->where('assistant_id', $assistant->id);
        }
        if ($approvalId) {
            $row = $query->where('id', $approvalId)->first();

            return $this->usableTarget($row, $assistant);
        }

        $conversationId = $conversation->id ?? (is_string($conversation) ? $conversation : null);
        if ($conversationId) {
            $match = (clone $query)->where('conversation_id', $conversationId)->orderByDesc('id')->first();
            $match = $this->usableTarget($match, $assistant);
            if ($match) {
                return $match;
            }
        }

        return $this->usableTarget($query->orderByDesc('id')->first(), $assistant);
    }

    private function usableTarget(?ToolApproval $row, ?Assistant $assistant): ?ToolApproval
    {
        if (! $row) {
            return null;
        }
        if ($assistant && ! $this->assistantMayManage($assistant, $row)) {
            return null;
        }

        return $row;
    }

    private function cannotManageMessage(?Assistant $assistant): string
    {
        if (! $assistant) {
            return 'No pending approval to handle.';
        }

        return 'No pending approval this assistant can handle. Spoken approve/reject only works for writes that are attached and gated on this assistant.';
    }

    private function visibleQuery(?User $user)
    {
        $query = ToolApproval::query();
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->isAdmin()) {
            return $query;
        }

        return $query->where('user_id', $user->id);
    }

    private function writePathState(ToolApproval $row, $result): void
    {
        if (! $row->conversation_id || ! $row->path_state_key) {
            return;
        }
        $conversation = Conversation::find($row->conversation_id);
        if (! $conversation) {
            return;
        }
        $state = $conversation->path_state ?? [];
        if (! is_array($state)) {
            $state = [];
        }
        $state[$row->path_state_key] = $result;
        if (! isset($state['tool_data']) || ! is_array($state['tool_data'])) {
            $state['tool_data'] = [];
        }
        $state['tool_data'][] = $result;
        $conversation->path_state = $state;
        $conversation->save();
    }
}
