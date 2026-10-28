<?php

namespace App\Services\Executors;

use App\Exceptions\TokenBudgetExceeded;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\User;
use App\Services\AssistantAskService;
use RuntimeException;

/**
 * Lets an outside agent (over MCP) or another assistant talk to a RichBot assistant.
 * Over MCP with no assistant named, it talks to the assistant the tool was published from.
 */
class AssistantChatExecutor
{
    private ?User $user;

    private ?Assistant $assistant = null;

    private ?Conversation $conversation = null;

    public function __construct($user = null)
    {
        $this->user = $user instanceof User ? $user : null;
    }

    public function setAssistant($assistant)
    {
        $this->assistant = $assistant instanceof Assistant ? $assistant : null;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation instanceof Conversation ? $conversation : null;
    }

    public function chat_with_assistant($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'chat_with_assistant needs a signed-in user.'];
        }
        $asker = app(AssistantAskService::class);
        $named = trim((string) ($arguments['assistant'] ?? ''));

        if ($named !== '') {
            $target = $asker->findAssistant($this->user, $named);
            if (! $target) {
                return ['success' => false, 'error' => 'No assistant you can use is called "'.$named.'". Use its exact name or id.'];
            }
        } elseif (! $this->conversation && $this->assistant) {
            $target = $this->assistant;
        } else {
            return ['success' => false, 'error' => 'assistant is required: the name or id of the assistant to talk to.'];
        }

        if ($this->conversation && $this->assistant && (int) $target->id === (int) $this->assistant->id) {
            return ['success' => false, 'error' => 'An assistant cannot chat with itself. Name a different assistant.'];
        }

        try {
            $result = $asker->ask(
                $this->user,
                $target,
                (string) ($arguments['message'] ?? ''),
                ($arguments['conversation_id'] ?? null) ?: null
            );
        } catch (TokenBudgetExceeded $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (RuntimeException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        return [
            'success' => true,
            'message' => 'Pass conversation_id back to continue this conversation.',
            'data' => $result,
        ];
    }
}
