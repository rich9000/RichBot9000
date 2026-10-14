<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\MediaTrigger;
use App\Models\RemoteRichbot;
use App\Services\RemoteRichbotAccess;

class MediaTriggerController extends Controller
{
    // Display a listing of the triggers for a given Richbot
    public function index($richbotId)
    {
        $richbot = $this->device($richbotId);
        $triggers = $richbot->mediaTriggers;

        return response()->json($triggers);
    }

    // Store a newly created trigger
    public function store(Request $request, $richbotId)
    {
        $richbot = $this->device($richbotId);

        $validated = $request->validate([
            'type' => 'required|string',
            'prompt' => 'required|string',
            'match_mode' => 'nullable|string|in:contains_word,starts_with,exact,contains',
            'target_type' => 'nullable|string|in:tool,assistant',
            'action' => 'required|string',
            'details' => 'nullable|string',
        ]);
        $validated['match_mode'] = $validated['match_mode'] ?? 'contains_word';
        $validated['target_type'] = $validated['target_type'] ?? 'tool';

        $trigger = $richbot->mediaTriggers()->create($validated);

        return response()->json($trigger, 201);
    }

    // Show a specific trigger
    public function show($richbotId, $triggerId)
    {
        $this->device($richbotId);
        $trigger = MediaTrigger::where('richbot_id', $richbotId)->findOrFail($triggerId);

        return response()->json($trigger);
    }

    // Update a trigger
    public function update(Request $request, $richbotId, $triggerId)
    {
        $this->device($richbotId);
        $trigger = MediaTrigger::where('richbot_id', $richbotId)->findOrFail($triggerId);

        $validated = $request->validate([
            'type' => 'required|string',
            'prompt' => 'required|string',
            'match_mode' => 'nullable|string|in:contains_word,starts_with,exact,contains',
            'target_type' => 'nullable|string|in:tool,assistant',
            'action' => 'required|string',
            'details' => 'nullable|string',
        ]);
        $validated['match_mode'] = $validated['match_mode'] ?? 'contains_word';
        $validated['target_type'] = $validated['target_type'] ?? 'tool';

        $trigger->update($validated);

        return response()->json($trigger);
    }

    // Delete a trigger
    public function destroy($richbotId, $triggerId)
    {
        $this->device($richbotId);
        $trigger = MediaTrigger::where('richbot_id', $richbotId)->findOrFail($triggerId);

        $trigger->delete();

        return response()->json(null, 204);
    }

    /**
     * The device, if the signed-in user owns it or is a device admin. Otherwise 404.
     */
    private function device($richbotId): RemoteRichbot
    {
        $richbot = RemoteRichbot::findOrFail($richbotId);
        if (! app(RemoteRichbotAccess::class)->canUse(auth()->user(), $richbot)) {
            abort(404);
        }

        return $richbot;
    }
}
