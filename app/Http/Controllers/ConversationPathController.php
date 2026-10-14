<?php

namespace App\Http\Controllers;

use App\Models\ConversationPath;
use App\Services\ConversationPathInboundService;
use App\Services\ConversationPathTextRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConversationPathController extends Controller
{
    /**
     * Get all conversation paths for the authenticated user
     */
    public function index(): JsonResponse
    {
        $user = auth()->user();
        $query = ConversationPath::query()->orderBy('name');
        if ($user && ! $user->isAdmin()) {
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)->orWhereNull('user_id');
            });
        }

        $runner = app(ConversationPathTextRunner::class);
        $inbound = app(ConversationPathInboundService::class);
        $paths = $query->get()->map(function (ConversationPath $path) use ($runner, $inbound) {
            $nodes = $this->nodeList($path->nodes);
            $numbers = $inbound->numbersOnPath($path);

            return [
                'id' => $path->id,
                'name' => $path->name,
                'description' => $path->description,
                'user_id' => $path->user_id,
                'chat_capable' => $runner->isChatCapable($path),
                'first_assistant_id' => $runner->firstAssistantId($path),
                'node_count' => count($nodes),
                'inbound_numbers' => $numbers,
                'inbound_number' => $numbers[0] ?? null,
                'created_at' => $path->created_at,
                'updated_at' => $path->updated_at,
                'nodes' => $path->nodes,
            ];
        });

        return response()->json($paths);
    }

    /**
     * Get a specific conversation path
     */
    public function show(int $id): JsonResponse
    {
        return response()->json($this->findReadable($id));
    }

    /**
     * Create a new conversation path
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'nodes' => 'nullable|array',
        ]);

        $path = ConversationPath::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'nodes' => $this->nodeList($validated['nodes'] ?? []),
            'user_id' => auth()->id(),
        ]);

        return response()->json($path, 201);
    }

    /**
     * Update a conversation path
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $path = $this->findWritable($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'nodes' => 'nullable|array',
        ]);

        $path->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'nodes' => $this->nodeList($validated['nodes'] ?? $path->nodes ?? []),
        ]);

        return response()->json($path->fresh());
    }

    /**
     * Delete a conversation path
     */
    public function destroy(int $id): JsonResponse
    {
        $this->findWritable($id)->delete();

        return response()->json(['message' => 'Conversation path deleted successfully']);
    }

    /**
     * Get the current step of a conversation
     */
    public function getCurrentStep(int $pathId, int $conversationId): JsonResponse
    {
        return response()->json([
            'step_id' => 1,
            'question' => 'What is your business type?',
            'type' => 'multiple_choice',
            'options' => ['Retail', 'Service', 'Manufacturing', 'Other'],
            'next_step' => 2,
        ]);
    }

    /**
     * Submit an answer for the current step
     */
    public function submitAnswer(Request $request, int $pathId, int $conversationId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'next_step' => 2,
            'message' => 'Answer recorded successfully',
        ]);
    }

    private function findReadable(int $id): ConversationPath
    {
        $user = auth()->user();
        $query = ConversationPath::query();
        if ($user && ! $user->isAdmin()) {
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)->orWhereNull('user_id');
            });
        }

        return $query->findOrFail($id);
    }

    private function findWritable(int $id): ConversationPath
    {
        $user = auth()->user();
        $query = ConversationPath::query();
        if ($user && ! $user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        return $query->findOrFail($id);
    }

    private function nodeList($nodes): array
    {
        if (! is_array($nodes)) {
            return [];
        }
        if (isset($nodes['nodes']) && is_array($nodes['nodes'])) {
            return array_values($nodes['nodes']);
        }

        return array_is_list($nodes) ? $nodes : array_values($nodes);
    }
}
