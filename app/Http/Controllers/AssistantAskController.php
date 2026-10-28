<?php

namespace App\Http\Controllers;

use App\Exceptions\TokenBudgetExceeded;
use App\Models\Assistant;
use App\Services\AssistantAskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AssistantAskController extends Controller
{
    /**
     * POST /api/assistants/{assistant}/ask {message, conversation_id?}
     * Sends one message and returns the reply. Pass conversation_id back to continue the thread.
     */
    public function ask(Request $request, Assistant $assistant, AssistantAskService $asker)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:'.AssistantAskService::MAX_MESSAGE],
            'conversation_id' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $result = $asker->ask($request->user(), $assistant, $data['message'], $data['conversation_id'] ?? null);
        } catch (TokenBudgetExceeded $e) {
            return response()->json($e->toArray(), 402);
        } catch (RuntimeException $e) {
            $status = match (true) {
                str_contains($e->getMessage(), 'not allowed') => 403,
                str_contains($e->getMessage(), 'not found') => 404,
                default => 422,
            };

            return response()->json(['success' => false, 'error' => $e->getMessage()], $status);
        } catch (\Throwable $e) {
            Log::error('[AssistantAsk] Failed', ['assistant_id' => $assistant->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'error' => 'The assistant could not answer: '.$e->getMessage()], 500);
        }

        return response()->json(['success' => true] + $result);
    }
}
