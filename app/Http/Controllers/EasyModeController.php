<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Services\AssistantChatService;
use App\Services\EasyModeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class EasyModeController extends Controller
{
    public function __construct(private EasyModeService $easyMode)
    {
    }

    public function show(Request $request, string $page): JsonResponse
    {
        try {
            return response()->json($this->easyMode->payload($request->user(), $page));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => 'required|string|max:64',
            'context' => 'nullable|array',
            'conversation_id' => 'nullable|string',
        ]);

        try {
            $conversation = $this->easyMode->startConversation(
                $request->user(),
                $validated['page'],
                $validated['context'] ?? [],
                $validated['conversation_id'] ?? null
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $page = $this->easyMode->payload($request->user(), $validated['page']);

        return response()->json([
            'conversation_id' => $conversation->id,
            'assistant' => $page['assistant'],
        ]);
    }

    public function transcribe(Request $request): JsonResponse
    {
        $request->validate([
            'audio' => 'required|file|max:20480',
        ]);

        try {
            $text = $this->easyMode->transcribe($request->file('audio'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['text' => $text]);
    }

    public function confirmDelete(Request $request, AssistantChatService $chat): JsonResponse
    {
        $validated = $request->validate([
            'conversation_id' => 'required|string',
            'token' => 'required|string|max:64',
            'decision' => 'required|in:delete,send,cancel',
        ]);

        $conversation = Conversation::query()->find($validated['conversation_id']);
        if (! $conversation || (int) $conversation->user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'That chat was not found.'], 404);
        }

        try {
            $result = $chat->confirmEasyModeDelete(
                $conversation,
                $request->user(),
                $validated['token'],
                $validated['decision']
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }
}
