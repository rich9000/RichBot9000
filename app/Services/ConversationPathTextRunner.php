<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\ConversationPath;
use App\Models\ScheduledCronbot;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class ConversationPathTextRunner
{
    public function __construct(
        private AssistantChatService $chat,
        private ConversationPathToolRunner $tools,
    ) {
    }

    public function nodeList(?array $nodes): array
    {
        if (!$nodes) {
            return [];
        }
        if (isset($nodes['nodes']) && is_array($nodes['nodes'])) {
            return $nodes['nodes'];
        }

        return array_is_list($nodes) ? $nodes : [];
    }

    public function firstAssistantId(ConversationPath $path): ?int
    {
        foreach ($this->nodeList($path->nodes) as $node) {
            $id = $this->assistantIdFromNode($node);
            if ($id) {
                return $id;
            }
        }

        return null;
    }

    public function isChatCapable(ConversationPath $path): bool
    {
        return $this->firstAssistantId($path) !== null;
    }

    public function startChat(?User $user, ConversationPath $path): Conversation
    {
        $assistantId = $this->firstAssistantId($path);
        $assistant = $assistantId ? Assistant::find($assistantId) : null;

        $conversation = Conversation::create([
            'title' => $path->name,
            'user_id' => $user?->id,
            'type' => 'chat',
            'status' => 'active',
            'assistant_id' => $assistant?->id,
            'model_id' => $assistant?->model_id,
            'system_message' => $assistant?->system_message,
            'conversation_path_id' => $path->id,
        ]);

        if ($assistant?->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }

        $this->emitOpeningSays($conversation, $path);

        return $conversation->fresh();
    }

    public function runCronbot(ScheduledCronbot $cronbot): Conversation
    {
        $path = $cronbot->conversationPath;
        $prompt = $cronbot->prompt ?: 'Run this scheduled CronBot.';

        if (!$path) {
            throw new \RuntimeException('Cronbot has no conversation path.');
        }

        return $this->runPathOnce($cronbot->user, $path, $prompt, [
            'title' => $cronbot->name ?: $path->name,
            'type' => 'cronbot',
            'path_state' => ['cronbot_id' => $cronbot->id],
            'fallback_assistant' => $cronbot->assistant,
        ]);
    }

    public function runAssistantCronbot(ScheduledCronbot $cronbot): Conversation
    {
        $assistant = $cronbot->assistant;
        if (!$assistant) {
            throw new \RuntimeException('Cronbot has no assistant.');
        }

        return $this->runAssistantOnce($cronbot->user, $assistant, $cronbot->prompt ?: 'Run this scheduled CronBot.', [
            'title' => $cronbot->name ?: $assistant->name,
            'type' => 'cronbot',
            'path_state' => ['cronbot_id' => $cronbot->id],
        ]);
    }

    public function runToolCronbot(ScheduledCronbot $cronbot): Conversation
    {
        $spec = $this->toolSpec($cronbot);
        if (! $spec['name']) {
            throw new \RuntimeException('Cronbot has no tool to run.');
        }
        $user = $cronbot->user;
        $tool = \App\Models\Tool::query()
            ->where(function ($query) use ($spec) {
                $query->where('name', $spec['name'])
                    ->orWhere('executor_method', $spec['name']);
            })
            ->first();
        if (! $tool) {
            throw new \RuntimeException('Tool '.$spec['name'].' was not found.');
        }
        if ($user && ! \App\Services\Tools\CatalogAccess::mayInvokeTool($user, $tool)) {
            throw new \RuntimeException('You cannot schedule '.$tool->name.'.');
        }

        $conversation = Conversation::create([
            'title' => $cronbot->name ?: $tool->name,
            'user_id' => $user?->id,
            'type' => 'cronbot',
            'status' => 'active',
            'assistant_id' => $cronbot->assistant_id,
            'model_id' => $cronbot->assistant?->model_id,
            'path_state' => ['cronbot_id' => $cronbot->id, 'tool_name' => $tool->name],
        ]);
        $conversation->addMessage('user', $cronbot->prompt ?: 'Run scheduled tool '.$tool->name.'.');

        $result = app(\App\Services\Tools\ToolDispatcher::class)->execute(
            $tool->name,
            $user,
            is_array($spec['arguments'] ?? null) ? $spec['arguments'] : [],
            $cronbot->assistant,
            $conversation,
            null,
            false,
            true,
        );
        $conversation->addMessage('tool', json_encode([
            'name' => $tool->name,
            'arguments' => $spec['arguments'] ?? [],
            'result' => $result,
            'source' => 'cronbot',
        ]));
        $conversation->addMessage('assistant', is_string($result) ? $result : json_encode($result));

        return $conversation->fresh();
    }

    public static function toolSpec(?ScheduledCronbot $cronbot): array
    {
        $tools = $cronbot?->tools;
        if (is_array($tools) && isset($tools['name'])) {
            return [
                'name' => (string) $tools['name'],
                'arguments' => $tools['arguments'] ?? ($tools['parameters'] ?? []),
            ];
        }
        if (is_array($tools) && isset($tools[0]['name'])) {
            return [
                'name' => (string) $tools[0]['name'],
                'arguments' => $tools[0]['arguments'] ?? ($tools[0]['parameters'] ?? []),
            ];
        }

        return ['name' => '', 'arguments' => []];
    }

    public function runAssistantOnce(?User $user, Assistant $assistant, string $prompt, array $options = []): Conversation
    {
        $conversation = Conversation::create([
            'title' => $options['title'] ?? $assistant->name,
            'user_id' => $user?->id,
            'type' => $options['type'] ?? 'chat',
            'status' => 'active',
            'assistant_id' => $assistant->id,
            'model_id' => $assistant->model_id,
            'system_message' => $assistant->system_message,
            'path_state' => $options['path_state'] ?? null,
        ]);

        if ($assistant->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }

        $conversation->addMessage('user', $prompt);
        $this->chat->runTurn($conversation, $assistant, $user);

        return $conversation->fresh();
    }

    public function runPathOnce(?User $user, ConversationPath $path, string $prompt, array $options = []): Conversation
    {
        $fallback = $options['fallback_assistant'] ?? null;
        $assistantId = $this->firstAssistantId($path) ?: ($fallback->id ?? null);
        $assistant = $assistantId ? Assistant::find($assistantId) : $fallback;

        $conversation = Conversation::create([
            'title' => $options['title'] ?? $path->name,
            'user_id' => $user?->id,
            'type' => $options['type'] ?? 'chat',
            'status' => 'active',
            'assistant_id' => $assistant?->id,
            'model_id' => $assistant?->model_id,
            'system_message' => $assistant?->system_message,
            'conversation_path_id' => $path->id,
            'path_state' => $options['path_state'] ?? null,
        ]);

        if ($assistant?->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }

        $ranAssistant = false;
        foreach ($this->nodeList($path->nodes) as $node) {
            $type = $node['type'] ?? '';
            $subtype = $node['subtype'] ?? '';

            if ($type === 'action' && $subtype === 'say') {
                $text = trim((string) ($node['content']['say_text'] ?? ''));
                if ($text !== '') {
                    $conversation->addMessage('assistant', $text);
                }
                continue;
            }

            if ($subtype === 'assistantTool') {
                $this->tools->run($conversation, $node);
                continue;
            }

            if ($type === 'action' && $subtype === 'assistant') {
                $nodeAssistant = Assistant::find($this->assistantIdFromNode($node));
                if (!$nodeAssistant) {
                    continue;
                }
                $conversation->assistant_id = $nodeAssistant->id;
                $conversation->save();
                $conversation->addMessage('user', $prompt);
                $this->chat->runTurn($conversation, $nodeAssistant, $user);
                $ranAssistant = true;
                continue;
            }

            if ($type === 'action' && in_array($subtype, ['hangup', 'transfer'], true)) {
                break;
            }
        }

        if (!$ranAssistant && $assistant) {
            $conversation->addMessage('user', $prompt);
            $this->chat->runTurn($conversation, $assistant, $user);
        }

        return $conversation->fresh();
    }

    private function emitOpeningSays(Conversation $conversation, ConversationPath $path): void
    {
        foreach ($this->nodeList($path->nodes) as $node) {
            if (($node['type'] ?? '') === 'action' && ($node['subtype'] ?? '') === 'assistant') {
                return;
            }
            if (($node['type'] ?? '') === 'action' && ($node['subtype'] ?? '') === 'say') {
                $text = trim((string) ($node['content']['say_text'] ?? ''));
                if ($text !== '') {
                    $conversation->addMessage('assistant', $text);
                }
            }
        }
    }

    private function assistantIdFromNode(array $node): ?int
    {
        if (($node['type'] ?? '') !== 'action' || ($node['subtype'] ?? '') !== 'assistant') {
            return null;
        }
        $id = $node['content']['assistantId'] ?? $node['content']['assistant_id'] ?? null;

        return $id ? (int) $id : null;
    }
}
