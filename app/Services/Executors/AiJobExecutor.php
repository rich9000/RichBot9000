<?php

namespace App\Services\Executors;

use App\Models\Conversation;
use App\Models\User;
use App\Services\AiJobService;

class AiJobExecutor
{
    private ?User $user = null;

    private ?Conversation $conversation = null;

    public function __construct($user = null)
    {
        $this->user = $user instanceof User ? $user : null;
    }

    public function setUser($user): void
    {
        $this->user = $user instanceof User ? $user : null;
    }

    public function setConversation($conversation): void
    {
        $this->conversation = $conversation instanceof Conversation ? $conversation : null;
    }

    public function job_create($arguments): array
    {
        if (! $this->user || ! $this->conversation) {
            return ['success' => false, 'error' => 'User and conversation required.'];
        }

        return app(AiJobService::class)->create($this->conversation, $this->user, is_array($arguments) ? $arguments : []);
    }

    public function run_playbook($arguments): array
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User required.'];
        }
        $arguments = is_array($arguments) ? $arguments : [];
        $fired = [
            'kind' => 'assistant',
            'id' => $this->conversation?->assistant_id,
        ];

        return app(AiJobService::class)->runPlaybook($this->user, $arguments, $this->conversation, $fired);
    }

    public function job_status($arguments): array
    {
        $arguments = is_array($arguments) ? $arguments : [];
        if (! empty($arguments['job_id']) && $this->user) {
            return app(AiJobService::class)->statusForJob($this->user, (int) $arguments['job_id']);
        }
        if (! $this->conversation) {
            return ['success' => false, 'error' => 'Conversation required.'];
        }

        return app(AiJobService::class)->status($this->conversation);
    }

    public function job_step_complete($arguments): array
    {
        if (! $this->user || ! $this->conversation) {
            return ['success' => false, 'error' => 'User and conversation required.'];
        }
        if (isset($arguments['result']) && is_string($arguments['result'])) {
            $decoded = json_decode($arguments['result'], true);
            if (is_array($decoded)) {
                $arguments['result'] = $decoded;
            }
        }

        return app(AiJobService::class)->completeStep($this->conversation, $this->user, is_array($arguments) ? $arguments : []);
    }

    public function job_cancel($arguments): array
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User required.'];
        }
        $arguments = is_array($arguments) ? $arguments : [];
        if (! empty($arguments['job_id'])) {
            return app(AiJobService::class)->cancelJob($this->user, (int) $arguments['job_id']);
        }
        if (! $this->conversation) {
            return ['success' => false, 'error' => 'Conversation required.'];
        }

        return app(AiJobService::class)->cancel($this->conversation, $this->user);
    }

    public function getMethodSchema(): array
    {
        return [
            [
                'name' => 'run_playbook',
                'description' => 'Start a playbook. Leave assistant_id empty to do it yourself. Pass assistant_id to run it on that assistant or a copy of yourself.',
                'parameters' => [
                    ['name' => 'playbook', 'type' => 'string', 'required' => true],
                    ['name' => 'goal', 'type' => 'string', 'required' => true],
                    ['name' => 'facts', 'type' => 'string', 'required' => false],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false],
                ],
            ],
            [
                'name' => 'job_create',
                'description' => 'Create a job task list from the user request',
                'parameters' => [
                    ['name' => 'goal', 'type' => 'string', 'required' => true],
                    ['name' => 'playbook', 'type' => 'string', 'required' => false],
                    ['name' => 'facts', 'type' => 'string', 'required' => false],
                ],
            ],
            [
                'name' => 'job_status',
                'description' => 'Show a job. Pass job_id for a run on another session.',
                'parameters' => [
                    ['name' => 'job_id', 'type' => 'integer', 'required' => false],
                ],
            ],
            [
                'name' => 'job_step_complete',
                'description' => 'Mark the current job step done',
                'parameters' => [
                    ['name' => 'note', 'type' => 'string', 'required' => false],
                    ['name' => 'survey_id', 'type' => 'integer', 'required' => false],
                    ['name' => 'campaign_id', 'type' => 'integer', 'required' => false],
                    ['name' => 'contact_id', 'type' => 'integer', 'required' => false],
                ],
            ],
            [
                'name' => 'job_cancel',
                'description' => 'Cancel a job. Pass job_id when the run is on another session.',
                'parameters' => [
                    ['name' => 'job_id', 'type' => 'integer', 'required' => false],
                ],
            ],
        ];
    }
}
