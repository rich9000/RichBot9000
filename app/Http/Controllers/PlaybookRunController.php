<?php

namespace App\Http\Controllers;

use App\Services\AiJobService;
use Illuminate\Http\Request;

class PlaybookRunController extends Controller
{
    public function store(Request $request, AiJobService $jobs)
    {
        $validated = $request->validate([
            'playbook' => 'required|string',
            'goal' => 'required|string',
            'facts' => 'nullable',
            'assistant_id' => 'required|integer|exists:assistants,id',
        ]);

        $result = $jobs->runPlaybook($request->user(), $validated, null, [
            'kind' => 'api',
            'id' => $request->user()->id,
        ]);
        if (! ($result['success'] ?? false)) {
            return response()->json($result, 422);
        }

        return response()->json($result['data'], 201);
    }

    public function show(Request $request, int $job, AiJobService $jobs)
    {
        $result = $jobs->statusForJob($request->user(), $job);
        if (! ($result['success'] ?? false)) {
            $status = ($result['error'] ?? '') === 'Not allowed.' ? 403 : 404;

            return response()->json($result, $status);
        }

        return response()->json($result['data']);
    }

    public function cancel(Request $request, int $job, AiJobService $jobs)
    {
        $result = $jobs->cancelJob($request->user(), $job);
        if (! ($result['success'] ?? false)) {
            $status = ($result['error'] ?? '') === 'Not allowed.' ? 403 : 404;

            return response()->json($result, $status);
        }

        return response()->json($result['data']);
    }
}
