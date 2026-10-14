<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Tool;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Support\Facades\Log;
use Throwable;

class ConversationPathToolRunner
{
    public function __construct(private ToolDispatcher $dispatcher)
    {
    }

    /**
     * Run assistantTool nodes (data or action) and store results on path_state.
     *
     * @return array<int, mixed>
     */
    public function run(Conversation $conversation, array $node): array
    {
        $tools = $node['content']['tools'] ?? [];
        if (! is_array($tools) || $tools === []) {
            if (! empty($node['content']['toolId'])) {
                $tools = [[
                    'toolId' => $node['content']['toolId'],
                    'parameters' => $node['content']['parameters'] ?? [],
                    'pathStateKey' => $node['content']['pathStateKey'] ?? null,
                ]];
            }
        }

        $user = $conversation->user ?: $conversation->conversationPath?->user;
        $pathState = $conversation->path_state ?? [];
        if (! isset($pathState['tool_data']) || ! is_array($pathState['tool_data'])) {
            $pathState['tool_data'] = [];
        }

        $results = [];
        foreach ($tools as $nodeTool) {
            if (! is_array($nodeTool)) {
                continue;
            }
            $toolId = $nodeTool['toolId'] ?? $nodeTool['tool_id'] ?? null;
            $tool = $toolId ? Tool::find($toolId) : null;
            if (! $tool) {
                Log::warning('[ConversationPathToolRunner] Tool not found', [
                    'toolId' => $toolId,
                    'conversation_id' => $conversation->id,
                ]);
                $results[] = ['success' => false, 'message' => 'Tool not found.'];
                continue;
            }

            $parameters = is_array($nodeTool['parameters'] ?? null) ? $nodeTool['parameters'] : [];
            $arguments = [];
            foreach ($parameters as $name => $value) {
                if (is_string($value) && str_starts_with($value, '#')) {
                    $resolved = app(ConversationPathService::class)->resolveUiVariable($value, $conversation);
                    $value = $resolved ?? $value;
                }
                $arguments[$name] = $value;
            }

            try {
                $data = $this->dispatcher->execute(
                    $tool->executor_method ?: $tool->name,
                    $user,
                    $arguments,
                    null,
                    $conversation
                );
            } catch (Throwable $e) {
                Log::error('[ConversationPathToolRunner] Tool failed', [
                    'tool' => $tool->name,
                    'tool_id' => $tool->id,
                    'conversation_id' => $conversation->id,
                    'error' => $e->getMessage(),
                ]);
                $data = [
                    'success' => false,
                    'message' => 'Tool failed: '.$tool->name,
                    'error' => $e->getMessage(),
                ];
            }

            $key = $nodeTool['pathStateKey'] ?? $nodeTool['path_state_key'] ?? null;
            if (is_array($data) && ! empty($data['pending_approval']) && ! empty($data['approval_id']) && is_string($key) && $key !== '') {
                app(\App\Services\Tools\ToolApprovalService::class)->setPathStateKey((int) $data['approval_id'], $key);
            }

            $pathState['tool_data'][] = $data;
            if (is_string($key) && $key !== '') {
                $pathState[$key] = $data;
            }
            $conversation->path_state = $pathState;
            $conversation->save();
            $results[] = $data;
        }

        return $results;
    }
}
