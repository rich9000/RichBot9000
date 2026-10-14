<?php

namespace App\Http\Controllers;

use App\Models\EventLog;
use App\Services\EventLogger;
use Illuminate\Http\Request;
use Yajra\DataTables\DataTables;

class EventLogController extends Controller
{
    /**
     * Display a listing of the event logs.
     *
     * @param  Request  $request
     * @return \Illuminate\Contracts\View\View|\Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            abort(403);
        }
        if (! $user->isAdmin() && ! $request->boolean('simple') && ! $request->boolean('user_specific')) {
            abort(403, 'Admin required.');
        }

        if ($request->boolean('simple')) {
            $user = $request->user();
            $query = EventLog::query()->latest()->limit(50);
            $targetId = $request->filled('user_id') ? (int) $request->input('user_id') : null;
            if ($targetId) {
                if (! $user?->isAdmin() && (int) $user?->id !== $targetId) {
                    abort(403, 'Admin required.');
                }
                $query->where('user_id', $targetId);
            } elseif (! $user?->isAdmin() || $request->boolean('user_specific', true)) {
                $query->where('user_id', $user?->id);
            }

            return response()->json($query->get()->map(fn (EventLog $row) => $this->present($row))->values());
        }

        $eventLogs = EventLog::with('user')->latest()->paginate(10);

        $isUserSpecific = $request->input('user_specific', false);

        if ($isUserSpecific) {
            // Get the authenticated user
            $user = $request->user();

            // Fetch event logs related to the current user
            $query = EventLog::where('user_id', $user->id)->latest();

            // Return JSON if the request expects JSON
            if ($request->wantsJson()) {
                return datatables()->eloquent($query)
                    ->addColumn('user.name', function ($eventLog) {
                        return $eventLog->user->name ?? 'N/A';
                    })
                    ->toJson();
            }

            // Return the view for web requests
            $eventLogs = $query->paginate(10);
            return view('eventlogs.index', compact('eventLogs'));
        }

        // Return JSON if the request expects JSON
        if ($request->wantsJson()) {
            $query = EventLog::with('user');

            return datatables()->eloquent($query)
                ->addColumn('user.name', function ($eventLog) {
                    return $eventLog->user->name ?? 'N/A';
                })
                ->toJson();
        }

        // Return the view for web requests
        return view('eventlogs.index', compact('eventLogs'));
    }

    /**
     * Display the specified event log.
     *
     * @param  EventLog  $eventLog
     * @param  Request  $request
     * @return \Illuminate\Contracts\View\View|\Illuminate\Http\JsonResponse
     */
    public function show(EventLog $eventLog, Request $request)
    {
        $user = $request->user();
        if (! $user?->isAdmin() && (int) $eventLog->user_id !== (int) $user?->id) {
            abort(403, 'Admin required.');
        }
        $eventLog->load('user');

        // Return JSON if the request expects JSON
        if ($request->wantsJson()) {
            return response()->json($this->present($eventLog));
        }

        // Return the view for web requests
        return view('eventlogs.show', compact('eventLog'));
    }

    private function present(EventLog $eventLog): array
    {
        $payload = $eventLog->toArray();
        $payload['data'] = EventLogger::scrub(is_array($eventLog->data) ? $eventLog->data : []);

        return $payload;
    }
}
