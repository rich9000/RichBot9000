<?php

namespace App\Http\Controllers;

use App\Models\SignalServer;
use App\Support\SignalRoomGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SignalServerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $servers = SignalServer::query()->with(['assistant:id,name', 'conversationPath:id,name'])->orderBy('name')->get();
        $pages = [];
        foreach (config('easy_mode.pages', []) as $key => $page) {
            $pages[] = ['key' => $key, 'title' => $page['title'] ?? $key];
        }

        return response()->json([
            'servers' => $servers->map(fn (SignalServer $server) => $this->payload($server))->values(),
            'easy_pages' => $pages,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $server = new SignalServer(['user_id' => $request->user()->id]);
        $this->fill($server, $request);
        $server->save();

        return response()->json($this->payload($server->fresh()), 201);
    }

    public function update(Request $request, SignalServer $signalServer): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->fill($signalServer, $request);
        $signalServer->save();

        return response()->json($this->payload($signalServer->fresh()));
    }

    public function destroy(Request $request, SignalServer $signalServer): JsonResponse
    {
        $this->authorizeAdmin($request);
        $signalServer->delete();

        return response()->json(['ok' => true]);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Admin only.');
    }

    private function fill(SignalServer $server, Request $request): void
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'audience' => 'required|in:admin,user',
            'group_name' => 'required|string|max:120',
            'group_id' => ['required', 'string', 'max:255', Rule::unique('signal_servers', 'group_id')->ignore($server->id)],
            'listener' => 'required|in:easy_mode,assistant,path',
            'easy_mode_page' => 'nullable|string|max:64',
            'assistant_id' => 'nullable|integer|exists:assistants,id',
            'conversation_path_id' => 'nullable|integer|exists:conversation_paths,id',
            'sender_name' => 'nullable|string|max:40',
            'status' => 'required|in:active,paused',
        ]);

        if (! SignalRoomGuard::allows(
            $data['group_id'],
            $data['group_name'],
            $data['group_id'],
            $data['group_name'],
            config('signal.blocked_group_names', [])
        )) {
            abort(422, 'That Signal room is blocked.');
        }

        if ($data['listener'] === 'easy_mode' && empty($data['easy_mode_page'])) {
            abort(422, 'Choose an Easy mode page.');
        }
        if ($data['listener'] === 'assistant' && empty($data['assistant_id'])) {
            abort(422, 'Choose an assistant.');
        }
        if ($data['listener'] === 'path' && empty($data['conversation_path_id'])) {
            abort(422, 'Choose a conversation path.');
        }

        $server->fill([
            'name' => $data['name'],
            'audience' => $data['audience'],
            'group_name' => $data['group_name'],
            'group_id' => $data['group_id'],
            'listener' => $data['listener'],
            'easy_mode_page' => $data['listener'] === 'easy_mode' ? $data['easy_mode_page'] : null,
            'assistant_id' => $data['listener'] === 'assistant' ? $data['assistant_id'] : null,
            'conversation_path_id' => $data['listener'] === 'path' ? $data['conversation_path_id'] : null,
            'sender_name' => $data['sender_name'] ?: 'Easy mode',
            'status' => $data['status'],
        ]);
        if (! $server->user_id) {
            $server->user_id = $request->user()->id;
        }
    }

    private function payload(SignalServer $server): array
    {
        return [
            'id' => $server->id,
            'name' => $server->name,
            'audience' => $server->audience,
            'group_name' => $server->group_name,
            'group_id' => $server->group_id,
            'listener' => $server->listener,
            'easy_mode_page' => $server->easy_mode_page,
            'assistant_id' => $server->assistant_id,
            'assistant_name' => $server->assistant?->name,
            'conversation_path_id' => $server->conversation_path_id,
            'conversation_path_name' => $server->conversationPath?->name,
            'sender_name' => $server->sender_name,
            'status' => $server->status,
        ];
    }
}
