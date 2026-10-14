<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Services\TeleprompterRoomService;
use App\Services\TeleprompterSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class TeleprompterController extends Controller
{
    public function __construct(
        private TeleprompterSessionService $sessions,
        private TeleprompterRoomService $rooms,
    ) {
    }

    public function session(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'prompt' => 'nullable|string|max:2000',
            'name' => 'nullable|string|max:120',
        ]);
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        try {
            return response()->json($this->sessions->createForUser(
                $user,
                $validated['prompt'] ?? null,
                $validated['name'] ?? null,
            ));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function hear(Request $request, Conversation $conversation): JsonResponse
    {
        $denied = $this->authorizeSession($request, $conversation);
        if ($denied) {
            return $denied;
        }
        $validated = $request->validate([
            'text' => 'required|string|max:8000',
        ]);
        try {
            $this->sessions->appendHeard($conversation, $validated['text']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function stop(Request $request, Conversation $conversation): JsonResponse
    {
        $denied = $this->authorizeSession($request, $conversation);
        if ($denied) {
            return $denied;
        }
        $validated = $request->validate([
            'audio_ms' => 'nullable|integer|min:0|max:86400000',
            'usage' => 'nullable|array',
        ]);
        try {
            $this->sessions->stop(
                $conversation,
                isset($validated['audio_ms']) ? (int) $validated['audio_ms'] : null,
                $validated['usage'] ?? null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function rooms(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        return response()->json([
            'rooms' => $this->rooms->listForUser((int) $user->id),
        ]);
    }

    public function room(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refresh' => 'sometimes|boolean',
            'name' => 'nullable|string|max:80',
            'replace_code' => 'nullable|string|max:32',
        ]);

        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        try {
            return response()->json($this->rooms->createRoom(
                (int) $user->id,
                (bool) ($validated['refresh'] ?? false),
                $validated['name'] ?? null,
                $validated['replace_code'] ?? null,
            ));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function join(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:32',
        ]);

        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }

        try {
            return response()->json($this->rooms->join($validated['code'], (int) $user->id));
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            $status = $message === 'That control code is not active.' ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }
    }

    private function authorizeSession(Request $request, Conversation $conversation): ?JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Authentication required.'], 401);
        }
        $owns = (int) $conversation->user_id === (int) $user->id;
        if (! $owns && ! $user->isAdmin() && (int) $user->id !== 1) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return null;
    }
}
