<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\SignalServer;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SignalInbound
{
    public function __construct(
        private EasyModeService $easyMode,
        private AssistantChatService $chat,
        private ConversationPathTextRunner $paths,
        private SignalRoom $room,
    ) {
    }

    /**
     * @param  array{message?: string, source?: string|null, timestamp?: mixed}  $row
     */
    public function deliver(SignalServer $server, array $row): void
    {
        $message = trim((string) ($row['message'] ?? ''));
        if (! $server->shouldHandle($message)) {
            return;
        }

        $user = $server->user;
        if (! $user) {
            return;
        }

        try {
            $conversation = $this->openConversation($server, $user, (string) ($row['source'] ?? ''));
            $assistant = $conversation->assistant_id
                ? Assistant::query()->find($conversation->assistant_id)
                : null;
            if (! $assistant) {
                throw new RuntimeException('Signal server '.$server->id.' has no assistant to answer.');
            }

            $conversation->addMessage('user', $message);
            $reply = trim($this->chat->runTurn($conversation, $assistant, $user));
            if ($reply === '') {
                return;
            }

            $this->room->sendTo($server->group_id, $server->group_name, $reply, $server->sender_name ?: 'Easy mode');
        } catch (\Throwable $e) {
            Log::warning('Signal inbound failed', [
                'server_id' => $server->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function openConversation(SignalServer $server, User $user, string $source): Conversation
    {
        $existing = Conversation::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where('path_state->signal->server_id', $server->id)
            ->where('path_state->signal->source', $source)
            ->latest('id')
            ->first();
        if ($existing) {
            return $existing;
        }

        $conversation = match ($server->listener) {
            'assistant' => $this->startAssistant($server, $user),
            'path' => $this->startPath($server, $user),
            default => $this->easyMode->startConversation($user, $server->easy_mode_page ?: 'admin-dashboard'),
        };
        $conversation->addToPathState('signal', [
            'server_id' => $server->id,
            'source' => $source,
        ]);

        return $conversation->fresh();
    }

    private function startAssistant(SignalServer $server, User $user): Conversation
    {
        $assistant = Assistant::query()->find($server->assistant_id);
        if (! $assistant) {
            throw new RuntimeException('Choose an assistant for this Signal server.');
        }

        $conversation = Conversation::create([
            'title' => $server->name,
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'assistant_id' => $assistant->id,
            'model_id' => $assistant->model_id,
            'system_message' => $assistant->system_message,
        ]);
        if ($assistant->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }

        return $conversation;
    }

    private function startPath(SignalServer $server, User $user): Conversation
    {
        $path = $server->conversationPath;
        if (! $path) {
            throw new RuntimeException('Choose a conversation path for this Signal server.');
        }

        return $this->paths->startChat($user, $path);
    }
}
