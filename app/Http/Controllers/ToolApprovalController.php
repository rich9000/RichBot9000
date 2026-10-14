<?php

namespace App\Http\Controllers;

use App\Models\ToolApproval;
use App\Services\Tools\ToolApprovalService;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ToolApprovalController extends Controller
{
    public function __construct(private ToolApprovalService $approvals)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $status = $request->input('status', 'pending');
        $query = ToolApproval::query()->with(['tool', 'assistant', 'resolver', 'user'])->orderByDesc('id');
        $user = $request->user();
        if (! $user->isAdmin()) {
            $query->where('user_id', $user->id);
        }
        if ($status === 'pending' || $status === null || $status === '') {
            $this->approvals->retireMissingTargets($user);
        }
        if ($status && $status !== 'all') {
            $query->where('status', $status);
        }

        return response()->json($query->limit(50)->get()->map(fn (ToolApproval $row) => $this->approvals->summary($row)));
    }

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'pending' => $this->approvals->pendingCount($user),
            'latest' => $this->approvals->latestPending($user),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $row = $this->owned($request, $id);

        return response()->json($this->approvals->summary($row->load(['tool', 'assistant', 'resolver', 'user'])));
    }

    public function approve(Request $request, int $id, ToolDispatcher $dispatcher): JsonResponse
    {
        $this->owned($request, $id);
        $result = $this->approvals->approve($request->user(), null, $id, $dispatcher);

        return response()->json($result, ($result['success'] ?? false) ? 200 : 422);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->owned($request, $id);
        $result = $this->approvals->reject($request->user(), null, $id, $request->input('reason'));

        return response()->json($result, ($result['success'] ?? false) ? 200 : 422);
    }

    private function owned(Request $request, int $id): ToolApproval
    {
        $row = ToolApproval::findOrFail($id);
        $user = $request->user();
        if (! $user->isAdmin() && (int) $row->user_id !== (int) $user->id) {
            abort(403);
        }

        return $row;
    }
}
