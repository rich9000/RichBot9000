<?php

namespace App\Services\Executors;

use App\Models\Assistant;
use App\Models\User;
use App\Services\Tools\ToolApprovalService;
use App\Services\Tools\ToolDispatcher;

class ApprovalExecutor
{
    private $user;
    private $conversation;
    private $assistant;

    public function __construct($user = null)
    {
        $this->user = $user instanceof User ? $user : null;
    }

    public function setConversation($conversation): void
    {
        $this->conversation = $conversation;
    }

    public function setAssistant($assistant): void
    {
        $this->assistant = $assistant instanceof Assistant ? $assistant : $this->assistant;
    }

    public function setUser($user): void
    {
        $this->user = $user instanceof User ? $user : $this->user;
    }

    public function approval_list($arguments): array
    {
        if (! $this->assistant) {
            return ['success' => true, 'pending' => []];
        }
        $conversationOnly = (bool) ($arguments['conversation_only'] ?? false);

        return [
            'success' => true,
            'pending' => app(ToolApprovalService::class)->listFor(
                $this->user,
                $this->conversation,
                $conversationOnly,
                $this->assistant
            ),
        ];
    }

    public function approval_check($arguments): array
    {
        if (! $this->assistant) {
            return ['success' => true, 'pending_approval' => false, 'message' => 'No matching approval found.'];
        }

        return app(ToolApprovalService::class)->check(
            $this->user,
            $this->conversation,
            $this->id($arguments),
            $this->assistant
        );
    }

    public function approval_approve($arguments): array
    {
        if (! $this->assistant) {
            return [
                'success' => false,
                'message' => 'Spoken approve only works on an assistant that has this write gated.',
            ];
        }

        return app(ToolApprovalService::class)->approve(
            $this->user,
            $this->conversation,
            $this->id($arguments),
            app(ToolDispatcher::class),
            $this->assistant
        );
    }

    public function approval_reject($arguments): array
    {
        if (! $this->assistant) {
            return [
                'success' => false,
                'message' => 'Spoken reject only works on an assistant that has this write gated.',
            ];
        }

        return app(ToolApprovalService::class)->reject(
            $this->user,
            $this->conversation,
            $this->id($arguments),
            $arguments['reason'] ?? null,
            $this->assistant
        );
    }

    private function id($arguments): ?int
    {
        $id = $arguments['approval_id'] ?? $arguments['id'] ?? null;

        return $id === null || $id === '' ? null : (int) $id;
    }

    public function getMethodSchema(): array
    {
        return [
            [
                'name' => 'approval_list',
                'description' => 'List pending tool approvals for this user',
                'strict' => true,
                'parameters' => [
                    ['name' => 'conversation_only', 'type' => 'boolean', 'required' => false, 'description' => 'Only this conversation'],
                ],
            ],
            [
                'name' => 'approval_check',
                'description' => 'Check whether an approval is still waiting',
                'strict' => true,
                'parameters' => [
                    ['name' => 'approval_id', 'type' => 'integer', 'required' => false, 'description' => 'Approval id'],
                ],
            ],
            [
                'name' => 'approval_approve',
                'description' => 'Approve a queued tool write',
                'strict' => true,
                'parameters' => [
                    ['name' => 'approval_id', 'type' => 'integer', 'required' => true, 'description' => 'Approval id'],
                ],
            ],
            [
                'name' => 'approval_reject',
                'description' => 'Reject a queued tool write',
                'strict' => true,
                'parameters' => [
                    ['name' => 'approval_id', 'type' => 'integer', 'required' => true, 'description' => 'Approval id'],
                    ['name' => 'reason', 'type' => 'string', 'required' => false, 'description' => 'Why it was rejected'],
                ],
            ],
        ];
    }
}
