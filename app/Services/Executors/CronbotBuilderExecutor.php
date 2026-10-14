<?php

namespace App\Services\Executors;

use App\Models\Assistant;
use App\Models\ScheduledCronbot;
use App\Models\Tool;
use App\Services\ConversationPathTextRunner;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class CronbotBuilderExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function cronbot_list($arguments)
    {
        $user = $this->user;
        if (! $user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = ScheduledCronbot::query()
            ->where('user_id', $user->id)
            ->with(['assistant:id,name'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (ScheduledCronbot $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function cronbot_get($arguments)
    {
        $cronbot = $this->findOwned($arguments['cronbot_id'] ?? null);
        if (! $cronbot) {
            return ['success' => false, 'error' => 'CronBot not found'];
        }

        return ['success' => true, 'data' => $this->present($cronbot)];
    }

    public function cronbot_create($arguments)
    {
        $user = $this->user;
        if (! $user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $type = $arguments['type'] ?? 'assistant';
        if (! in_array($type, ['assistant', 'conversation_path', 'tool', 'playbook'], true)) {
            $type = 'assistant';
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'prompt' => $type === 'tool' ? 'nullable|string' : 'required|string',
            'tool_name' => $type === 'tool' ? 'required|string' : 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $next = $arguments['next_run_at'] ?? Carbon::now()->addHour()->toDateTimeString();
            $payload = [
                'user_id' => $user->id,
                'name' => $arguments['name'],
                'description' => $arguments['description'] ?? null,
                'type' => $type,
                'prompt' => $arguments['prompt'] ?? '',
                'is_repeating' => (bool) ($arguments['is_repeating'] ?? false),
                'schedule' => $arguments['schedule'] ?? null,
                'next_run_at' => $next,
                'is_active' => false,
                'status' => 'paused',
                'assistant_id' => null,
                'conversation_path_id' => null,
                'tools' => null,
            ];
            if ($type === 'tool') {
                $tool = Tool::query()
                    ->where(function ($query) use ($arguments) {
                        $query->where('name', $arguments['tool_name'])
                            ->orWhere('executor_method', $arguments['tool_name']);
                    })
                    ->first();
                if (! $tool || ! CatalogAccess::mayInvokeTool($user, $tool)) {
                    return ['success' => false, 'error' => 'Tool not found or not available'];
                }
                $args = $arguments['tool_arguments'] ?? [];
                if (is_string($args) && $args !== '') {
                    $decoded = json_decode($args, true);
                    $args = is_array($decoded) ? $decoded : [];
                }
                if (! is_array($args)) {
                    $args = [];
                }
                $payload['tools'] = [['name' => $tool->name, 'arguments' => $args]];
                $payload['prompt'] = $arguments['prompt'] ?: 'Run scheduled tool '.$tool->name.'.';
            } elseif ($type === 'conversation_path') {
                $pathId = $arguments['conversation_path_id'] ?? null;
                if (! $pathId) {
                    return ['success' => false, 'error' => 'Pick a conversation path'];
                }
                $payload['conversation_path_id'] = $pathId;
                $payload['prompt'] = $arguments['prompt'] ?: 'Run this scheduled CronBot.';
            } else {
                $assistantId = $arguments['assistant_id'] ?? null;
                if ($assistantId) {
                    $assistant = Assistant::find($assistantId);
                    if (! $assistant || ! CatalogAccess::mayUseAssistant($user, $assistant)) {
                        return ['success' => false, 'error' => 'Assistant not found'];
                    }
                } else {
                    $assistantId = CatalogAccess::usableAssistantsQuery($user)->orderBy('name')->value('id');
                }
                if (! $assistantId) {
                    return ['success' => false, 'error' => 'Pick an assistant for this CronBot'];
                }
                $payload['assistant_id'] = $assistantId;
            }
            if ($type === 'playbook') {
                $slug = trim((string) ($arguments['playbook'] ?? ''));
                if ($slug === '') {
                    return ['success' => false, 'error' => 'Pick a playbook'];
                }
                $payload['scheduling_metadata'] = ['playbook' => $slug];
            }
            $cronbot = ScheduledCronbot::create($payload);

            return ['success' => true, 'data' => $this->present($cronbot->fresh(['assistant', 'conversationPath']))];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function cronbot_update($arguments)
    {
        $cronbot = $this->findOwned($arguments['cronbot_id'] ?? null);
        if (! $cronbot) {
            return ['success' => false, 'error' => 'CronBot not found'];
        }
        $payload = [];
        foreach (['name', 'description', 'prompt', 'schedule', 'next_run_at'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (array_key_exists('is_repeating', $arguments)) {
            $payload['is_repeating'] = (bool) $arguments['is_repeating'];
        }
        if (array_key_exists('is_active', $arguments)) {
            $payload['is_active'] = (bool) $arguments['is_active'];
            $payload['status'] = $payload['is_active'] ? 'active' : 'paused';
        }
        if (! empty($arguments['assistant_id'])) {
            $assistant = Assistant::find($arguments['assistant_id']);
            if (! $assistant || ! CatalogAccess::mayUseAssistant($this->user, $assistant)) {
                return ['success' => false, 'error' => 'Assistant not found'];
            }
            $payload['assistant_id'] = $assistant->id;
            $payload['type'] = 'assistant';
            $payload['conversation_path_id'] = null;
            $payload['tools'] = null;
        }
        if (! empty($arguments['conversation_path_id'])) {
            $payload['type'] = 'conversation_path';
            $payload['conversation_path_id'] = (int) $arguments['conversation_path_id'];
            $payload['assistant_id'] = null;
            $payload['tools'] = null;
        }
        if (! empty($arguments['tool_name'])) {
            $tool = Tool::query()
                ->where(function ($query) use ($arguments) {
                    $query->where('name', $arguments['tool_name'])
                        ->orWhere('executor_method', $arguments['tool_name']);
                })
                ->first();
            if (! $tool || ! CatalogAccess::mayInvokeTool($this->user, $tool)) {
                return ['success' => false, 'error' => 'Tool not found or not available'];
            }
            $args = $arguments['tool_arguments'] ?? [];
            if (is_string($args) && $args !== '') {
                $decoded = json_decode($args, true);
                $args = is_array($decoded) ? $decoded : [];
            }
            $payload['type'] = 'tool';
            $payload['assistant_id'] = null;
            $payload['conversation_path_id'] = null;
            $payload['tools'] = [['name' => $tool->name, 'arguments' => is_array($args) ? $args : []]];
        }
        if ($payload) {
            $cronbot->update($payload);
        }

        return ['success' => true, 'data' => $this->present($cronbot->fresh(['assistant', 'conversationPath']))];
    }

    public function cronbot_delete($arguments)
    {
        $cronbot = $this->findOwned($arguments['cronbot_id'] ?? null);
        if (! $cronbot) {
            return ['success' => false, 'error' => 'CronBot not found'];
        }
        $id = $cronbot->id;
        $cronbot->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function cronbot_trigger($arguments)
    {
        $cronbot = $this->findOwned($arguments['cronbot_id'] ?? null);
        if (! $cronbot) {
            return ['success' => false, 'error' => 'CronBot not found'];
        }
        $basePath = base_path();
        $output = [];
        $returnCode = 0;
        exec('cd '.escapeshellarg($basePath).' && php artisan cronbots:run --run-id='.((int) $cronbot->id).' 2>&1', $output, $returnCode);

        return [
            'success' => $returnCode === 0,
            'data' => [
                'id' => $cronbot->id,
                'output' => implode("\n", $output),
                'return_code' => $returnCode,
            ],
        ];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'cronbot_list',
                'description' => 'List CronBots for this user',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'cronbot_get',
                'description' => 'Get one CronBot',
                'strict' => true,
                'parameters' => [
                    ['name' => 'cronbot_id', 'type' => 'integer', 'required' => true, 'description' => 'CronBot id'],
                ],
            ],
            [
                'name' => 'cronbot_create',
                'description' => 'Create a paused CronBot. type is assistant (run an assistant with a prompt), conversation_path, tool (run one tool with arguments), or playbook (start a playbook with the prompt as facts). After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'CronBot name'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'assistant, conversation_path, tool, or playbook'],
                    ['name' => 'playbook', 'type' => 'string', 'required' => false, 'description' => 'Playbook slug when type is playbook'],
                    ['name' => 'prompt', 'type' => 'string', 'required' => false, 'description' => 'Prompt sent to the assistant on each run. Optional for tool CronBots.'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant to run when type is assistant'],
                    ['name' => 'conversation_path_id', 'type' => 'integer', 'required' => false, 'description' => 'Conversation path id when type is conversation_path'],
                    ['name' => 'tool_name', 'type' => 'string', 'required' => false, 'description' => 'Tool to run when type is tool'],
                    ['name' => 'tool_arguments', 'type' => 'string', 'required' => false, 'description' => 'JSON object of arguments for the scheduled tool'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Short description'],
                    ['name' => 'next_run_at', 'type' => 'string', 'required' => false, 'description' => 'When to run next (datetime)'],
                    ['name' => 'schedule', 'type' => 'string', 'required' => false, 'description' => 'Cron expression if repeating'],
                    ['name' => 'is_repeating', 'type' => 'boolean', 'required' => false, 'description' => 'Whether it repeats'],
                ],
            ],
            [
                'name' => 'cronbot_update',
                'description' => 'Update a CronBot this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'cronbot_id', 'type' => 'integer', 'required' => true, 'description' => 'CronBot id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'CronBot name'],
                    ['name' => 'prompt', 'type' => 'string', 'required' => false, 'description' => 'Prompt'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant to run'],
                    ['name' => 'conversation_path_id', 'type' => 'integer', 'required' => false, 'description' => 'Conversation path id when this is a path CronBot'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'assistant, conversation_path, tool, or playbook'],
                    ['name' => 'playbook', 'type' => 'string', 'required' => false, 'description' => 'Playbook slug when type is playbook'],
                    ['name' => 'tool_name', 'type' => 'string', 'required' => false, 'description' => 'Tool name if this is a tool CronBot'],
                    ['name' => 'tool_arguments', 'type' => 'string', 'required' => false, 'description' => 'JSON arguments for a tool CronBot'],
                    ['name' => 'next_run_at', 'type' => 'string', 'required' => false, 'description' => 'When to run next'],
                    ['name' => 'schedule', 'type' => 'string', 'required' => false, 'description' => 'Cron expression'],
                    ['name' => 'is_repeating', 'type' => 'boolean', 'required' => false, 'description' => 'Whether it repeats'],
                    ['name' => 'is_active', 'type' => 'boolean', 'required' => false, 'description' => 'Enable or pause'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Short description'],
                ],
            ],
            [
                'name' => 'cronbot_delete',
                'description' => 'Delete a CronBot this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'cronbot_id', 'type' => 'integer', 'required' => true, 'description' => 'CronBot id'],
                ],
            ],
            [
                'name' => 'cronbot_trigger',
                'description' => 'Run a CronBot now',
                'strict' => true,
                'parameters' => [
                    ['name' => 'cronbot_id', 'type' => 'integer', 'required' => true, 'description' => 'CronBot id'],
                ],
            ],
        ];
    }

    private function findOwned($id): ?ScheduledCronbot
    {
        if (! $id || ! $this->user) {
            return null;
        }

        return ScheduledCronbot::query()
            ->where('user_id', $this->user->id)
            ->with(['assistant:id,name', 'conversationPath:id,name'])
            ->find($id);
    }

    private function present(ScheduledCronbot $cronbot): array
    {
        $spec = ConversationPathTextRunner::toolSpec($cronbot);

        return [
            'id' => $cronbot->id,
            'name' => $cronbot->name,
            'description' => $cronbot->description,
            'prompt' => $cronbot->prompt,
            'type' => $cronbot->type,
            'assistant_id' => $cronbot->assistant_id,
            'assistant' => $cronbot->assistant?->name,
            'conversation_path_id' => $cronbot->conversation_path_id,
            'conversation_path' => $cronbot->conversationPath?->name,
            'tool_name' => $spec['name'] ?: null,
            'tool_arguments' => $spec['arguments'] ?: null,
            'schedule' => $cronbot->schedule,
            'next_run_at' => optional($cronbot->next_run_at)?->toDateTimeString(),
            'is_active' => (bool) $cronbot->is_active,
            'is_repeating' => (bool) $cronbot->is_repeating,
        ];
    }
}
