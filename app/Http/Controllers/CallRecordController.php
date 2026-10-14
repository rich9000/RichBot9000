<?php

namespace App\Http\Controllers;

use App\Services\CallRecordPurgeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CallRecordController extends Controller
{
    public function purge(Request $request, CallRecordPurgeService $purge): JsonResponse
    {
        $this->ensureAdmin($request);
        $validated = $request->validate([
            'assistant_id' => 'nullable|integer|exists:assistants,id',
            'path_id' => 'nullable|integer|exists:conversation_paths,id',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'dry_run' => 'nullable|boolean',
            'confirm' => 'nullable|boolean',
        ]);
        $dryRun = $request->boolean('dry_run', true);
        if (! $dryRun && ! $request->boolean('confirm')) {
            return response()->json([
                'success' => false,
                'error' => 'Count the records first, then confirm the delete.',
            ], 422);
        }

        try {
            $result = $purge->purge($validated, $dryRun, $request->user(), 'admin');
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function retention(Request $request, CallRecordPurgeService $purge): JsonResponse
    {
        $this->ensureAdmin($request);
        $validated = $request->validate([
            'assistant_id' => 'nullable|integer|exists:assistants,id',
            'path_id' => 'nullable|integer|exists:conversation_paths,id',
            'days' => 'nullable|integer|min:1|max:3650',
        ]);
        $days = $request->exists('days') && $request->input('days') !== null && $request->input('days') !== ''
            ? (int) $validated['days']
            : null;

        try {
            $result = $purge->setRetention(
                isset($validated['assistant_id']) ? (int) $validated['assistant_id'] : null,
                isset($validated['path_id']) ? (int) $validated['path_id'] : null,
                $days
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    private function ensureAdmin(Request $request): void
    {
        if (! $request->user()?->isAdmin()) {
            abort(403, 'Only an admin can delete call records.');
        }
    }
}
