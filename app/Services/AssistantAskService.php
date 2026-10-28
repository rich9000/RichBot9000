<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use RuntimeException;

/**
 * One request in, one reply out: send a message to an assistant and get its answer.
 * Used by POST /api/assistants/{assistant}/ask and the chat_with_assistant tool.
 * Pass the returned conversation_id back to keep talking in the same thread.
 */
class AssistantAskService
{
    /** How deep assistants may ask each other (A asks B asks C) before it stops. */
    public const MAX_DEPTH = 3;

    public const MAX_MESSAGE = 20000;

    private static int $depth = 0;

    public function __construct(private AssistantChatService $chat)
    {
    }

    /**
     * @return array{conversation_id: string, assistant_id: int, assistant: string, reply: string}
     *
     * @throws RuntimeException when the user may not use the assistant or the conversation does not fit.
     * @throws \App\Exceptions\TokenBudgetExceeded when the account is out of tokens.
     */
    public function ask(User $user, Assistant $assistant, string $message, ?string $conversationId = null): array
    {
        $message = trim($message);
        if ($message === '') {
            throw new RuntimeException('message is required.');
        }
        if (mb_strlen($message) > self::MAX_MESSAGE) {
            throw new RuntimeException('message is longer than '.self::MAX_MESSAGE.' characters.');
        }
        if (! CatalogAccess::mayUseAssistant($user, $assistant)) {
            throw new RuntimeException('You are not allowed to use this assistant.');
        }
        if (self::$depth >= self::MAX_DEPTH) {
            throw new RuntimeException('Assistants are already '.self::MAX_DEPTH.' deep asking each other. Answer without asking another assistant.');
        }

        TokenBudget::assertCanSpend($user->id);

        $conversation = $conversationId
            ? $this->continueConversation($user, $assistant, $conversationId)
            : $this->startConversation($user, $assistant);

        $conversation->addMessage('user', $message);

        self::$depth++;
        try {
            $reply = $this->chat->runTurn($conversation, $assistant, $user);
        } finally {
            self::$depth--;
        }

        return [
            'conversation_id' => (string) $conversation->id,
            'assistant_id' => (int) $assistant->id,
            'assistant' => (string) $assistant->name,
            'reply' => $reply,
        ];
    }

    /**
     * Find an assistant the user may use by id or by name. The user's own assistant wins a name tie.
     */
    public function findAssistant(User $user, string|int $idOrName): ?Assistant
    {
        $needle = trim((string) $idOrName);
        if ($needle === '') {
            return null;
        }
        $query = CatalogAccess::usableAssistantsQuery($user)->setEagerLoads([]);
        if (ctype_digit($needle)) {
            $byId = (clone $query)->where('assistants.id', (int) $needle)->first();
            if ($byId) {
                return $byId;
            }
        }

        return $query->whereRaw('LOWER(assistants.name) = ?', [mb_strtolower($needle)])
            ->orderByRaw('assistants.user_id = ? DESC', [$user->id])
            ->orderBy('assistants.id')
            ->first();
    }

    private function startConversation(User $user, Assistant $assistant): Conversation
    {
        $conversation = Conversation::create([
            'title' => $assistant->name,
            'assistant_id' => $assistant->id,
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'model_id' => $assistant->model_id,
            'system_message' => $assistant->system_message,
        ]);
        if ($assistant->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }

        return $conversation;
    }

    private function continueConversation(User $user, Assistant $assistant, string $conversationId): Conversation
    {
        $conversation = Conversation::find($conversationId);
        if (! $conversation || ! $user->can('update', $conversation)) {
            throw new RuntimeException('Conversation not found.');
        }
        if ((int) $conversation->assistant_id !== (int) $assistant->id) {
            throw new RuntimeException('That conversation is with a different assistant. Leave conversation_id out to start a new one.');
        }
        if ($conversation->isTeleprompter()) {
            throw new RuntimeException('Teleprompter conversations are read-only.');
        }

        return $conversation;
    }
}
