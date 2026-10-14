<?php

namespace App\Http\Controllers;

use App\Models\MeetingMember;
use App\Services\MeetingRecordingService;
use App\Services\MeetingService;
use Illuminate\Http\Request;

class MeetingJoinController extends Controller
{
    public function __construct(private MeetingService $meetings)
    {
    }

    public function show(string $token)
    {
        $member = $this->member($token);
        if (! $member) {
            return response()->json(['message' => 'This meeting link is invalid.'], 404);
        }
        $meeting = $member->meeting;
        $member->last_seen_at = now();
        $member->save();

        return response()->json($this->meetings->presentJoin($meeting, $member));
    }

    public function heartbeat(string $token)
    {
        $member = $this->member($token);
        if (! $member) {
            return response()->json(['message' => 'This meeting link is invalid.'], 404);
        }
        if (! $member->joined_at) {
            $member->joined_at = now();
        }
        if ($member->rsvp === 'pending') {
            $member->rsvp = 'accepted';
        }
        $member->last_seen_at = now();
        $member->save();

        return response()->json(['ok' => true, 'status' => $member->meeting->status]);
    }

    public function startRecording(Request $request, string $token)
    {
        $member = $this->member($token);
        if (! $member) {
            return response()->json(['message' => 'This meeting link is invalid.'], 404);
        }
        $kind = $member->role === 'presenter' ? 'presenter_audio' : 'attendee_audio';
        $recording = app(MeetingRecordingService::class)->startTake(
            $member->meeting,
            $member,
            $member->user_id,
            $kind
        );

        return response()->json(['id' => $recording->id, 'kind' => $recording->kind], 201);
    }

    public function chunk(Request $request, string $token, $recording)
    {
        $member = $this->member($token);
        if (! $member) {
            return response()->json(['message' => 'This meeting link is invalid.'], 404);
        }
        $row = $member->meeting->recordings()->findOrFail($recording);
        if ((int) $row->meeting_member_id !== (int) $member->id) {
            return response()->json(['message' => 'This recording is not yours.'], 403);
        }
        $request->validate([
            'chunk' => 'required|file|max:2048',
            'seq' => 'required|integer|min:0',
            'duration_ms' => 'nullable|integer',
        ]);
        $recent = $row->chunks()->where('received_at', '>=', now()->subMinute())->count();
        if ($recent >= (int) config('meeting_takeaway.chunk_max_per_minute', 20)) {
            return response()->json(['message' => 'Too many chunks.'], 429);
        }
        $chunk = app(MeetingRecordingService::class)->storeChunk(
            $row,
            $request->file('chunk'),
            (int) $request->input('seq'),
            $request->input('duration_ms') ? (int) $request->input('duration_ms') : null
        );

        return response()->json(['id' => $chunk->id, 'seq' => $chunk->seq], 201);
    }

    private function member(string $token): ?MeetingMember
    {
        return MeetingMember::query()
            ->where('invite_token', $token)
            ->with('meeting')
            ->first();
    }
}
