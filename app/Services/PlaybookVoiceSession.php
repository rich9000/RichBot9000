<?php

namespace App\Services;

use App\Models\Conversation;

class PlaybookVoiceSession
{
    public const TOOLS = [
        'run_playbook',
        'job_status',
        'job_step_complete',
        'job_cancel',
    ];

    public function handles(?string $name): bool
    {
        return $name && in_array($name, self::TOOLS, true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array<string, mixed>>
     */
    public function mergeTools(array $tools): array
    {
        $names = [];
        foreach ($tools as $tool) {
            $name = $tool['name'] ?? ($tool['function']['name'] ?? null);
            if ($name) {
                $names[] = $name;
            }
        }
        foreach ($this->tools() as $tool) {
            if (! in_array($tool['name'], $names, true)) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function sessionUpdate(?Conversation $conversation, ?string $toolName = null): ?array
    {
        if ($toolName !== null && ! $this->handles($toolName)) {
            return null;
        }
        if (! $conversation) {
            return null;
        }
        $jobs = app(AiJobService::class);
        $job = $jobs->forConversation($conversation);
        if (! $job) {
            return null;
        }
        $presented = $jobs->present($job);
        $brief = $jobs->currentBrief($conversation);
        $instructions = $brief !== ''
            ? $brief
            : 'Job '.$job->id.' status: '.($presented['status'] ?? $job->status);

        return [
            'type' => 'session.update',
            'session' => [
                'instructions' => $instructions,
                'tools' => $this->mergeTools([]),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tools(): array
    {
        return [
            $this->tool('run_playbook', 'Start a playbook. Leave assistant_id empty to do the steps yourself on this call. Pass assistant_id to start it on that assistant, or your own id for a copy, and then keep talking.', [
                'playbook' => ['type' => 'string', 'description' => 'Playbook slug'],
                'goal' => ['type' => 'string', 'description' => 'What this run should do'],
                'facts' => ['type' => 'string', 'description' => 'JSON object of facts for this one item'],
                'assistant_id' => ['type' => 'integer', 'description' => 'Optional. Another assistant, or your own id for a copy.'],
            ], ['playbook', 'goal']),
            $this->tool('job_status', 'Read a playbook run. Pass job_id to read one you started elsewhere.', [
                'job_id' => ['type' => 'integer', 'description' => 'Job id returned by run_playbook'],
            ], []),
            $this->tool('job_step_complete', 'Mark the current step done when you are doing the playbook yourself.', [
                'note' => ['type' => 'string', 'description' => 'What was done'],
                'job_id' => ['type' => 'integer'],
            ], []),
            $this->tool('job_cancel', 'Cancel a playbook run. Pass job_id when the run is on another session.', [
                'job_id' => ['type' => 'integer', 'description' => 'Job id to cancel'],
            ], []),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  array<int, string>  $required
     * @return array<string, mixed>
     */
    private function tool(string $name, string $description, array $properties, array $required): array
    {
        return [
            'type' => 'function',
            'name' => $name,
            'description' => $description,
            'parameters' => [
                'type' => 'object',
                'properties' => $properties === [] ? (object) [] : $properties,
                'required' => $required,
            ],
        ];
    }
}
