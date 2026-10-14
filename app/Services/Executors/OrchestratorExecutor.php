<?php

namespace App\Services\Executors;

use App\Models\Conversation;
use App\Models\User;
use App\Services\OrchestratorService;

class OrchestratorExecutor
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

    public function orchestrator_list_departments($arguments): array
    {
        if (! $this->user || ! $this->conversation) {
            return ['success' => false, 'error' => 'User and conversation required.'];
        }
        $service = app(OrchestratorService::class);
        $orchestrator = $service->forConversation($this->conversation);
        if (! $orchestrator) {
            return ['success' => false, 'error' => 'No orchestrator on this conversation.'];
        }

        return [
            'success' => true,
            'data' => $service->departmentsFor($orchestrator, $this->user)->all(),
        ];
    }

    public function orchestrator_route_to($arguments): array
    {
        if (! $this->user || ! $this->conversation) {
            return ['success' => false, 'error' => 'User and conversation required.'];
        }
        $assistantId = (int) ($arguments['assistant_id'] ?? 0);
        if (! $assistantId) {
            return ['success' => false, 'error' => 'assistant_id is required.'];
        }

        return app(OrchestratorService::class)->route($this->conversation, $this->user, $assistantId);
    }

    public function orchestrator_return_home($arguments): array
    {
        if (! $this->user || ! $this->conversation) {
            return ['success' => false, 'error' => 'User and conversation required.'];
        }

        return app(OrchestratorService::class)->returnHome($this->conversation, $this->user);
    }

    public function orchestrator_show_page($arguments): array
    {
        $path = trim((string) ($arguments['path'] ?? ''));
        if ($path === '') {
            return ['success' => false, 'error' => 'path is required.'];
        }
        $service = app(OrchestratorService::class);
        $orchestrator = ($this->conversation && $this->user)
            ? $service->forConversation($this->conversation)
            : null;
        $resolved = $service->navigateIntent($this->conversation)
            ?: ($orchestrator
                ? $service->resolveNavigatePath($path, $orchestrator, $this->user)
                : $service->normalizeAppPath($path));
        if (! $resolved || ! str_starts_with(strtok($resolved, '?') ?: $resolved, '/')) {
            return ['success' => false, 'error' => 'path must start with /'];
        }
        if ($this->conversation && $this->user) {
            $latest = $this->conversation->messages()->where('role', 'user')->latest('id')->value('content');
            $jobs = app(\App\Services\AiJobService::class);
            if (is_string($latest) && $jobs->imageGoal($latest)) {
                return [
                    'success' => false,
                    'error' => 'Do not open the Images page instead of generating. Call openai_generate_image once with the prompt. A confirmation appears and nothing is generated until the user presses Generate.',
                ];
            }
            if (is_string($latest) && $jobs->displayChangeGoal($latest)) {
                return [
                    'success' => false,
                    'error' => 'Do not open the Displays page instead of changing it. Call update_display once. A confirmation appears and the screen does not change until the user presses Update.',
                ];
            }
            if (is_string($latest) && $jobs->answerKind($latest)) {
                $jobs->create($this->conversation, $this->user, ['goal' => $latest]);
            }
        }

        return [
            'success' => true,
            'message' => 'Opening '.$resolved,
            'data' => [
                'navigate' => $resolved,
                'layout' => 'easy',
            ],
        ];
    }

    public function getMethodSchema(): array
    {
        return [
            [
                'name' => 'orchestrator_list_departments',
                'description' => 'List departments available for routing',
                'parameters' => [],
            ],
            [
                'name' => 'orchestrator_route_to',
                'description' => 'Route conversation to a department assistant',
                'parameters' => [
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => true],
                ],
            ],
            [
                'name' => 'orchestrator_return_home',
                'description' => 'Return to the orchestrator primary assistant',
                'parameters' => [],
            ],
            [
                'name' => 'orchestrator_show_page',
                'description' => 'Show an app page under easy layout',
                'parameters' => [
                    ['name' => 'path', 'type' => 'string', 'required' => true],
                ],
            ],
        ];
    }
}
