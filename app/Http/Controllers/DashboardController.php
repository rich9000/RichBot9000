<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Assistant;
use App\Models\ScheduledCronbot;
use App\Models\Tool;
use App\Models\Conversation;
use App\Models\EventLog;
use App\Models\Contact;
use App\Models\Integration;
use App\Models\Survey;
use App\Models\Pipeline;
use App\Models\Queue;
use App\Models\RemoteRichbot;
use App\Models\User;
use App\Models\ConversationPath;
use App\Models\SqlRequest;
use App\Models\CliRequest;
use App\Http\Controllers\BareWebsocketServerController;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function getStats()
    {
        return response()->json([
            'activeAssistants' => Assistant::count(),
            'activeCronbots' => ScheduledCronbot::where('is_active', true)->count(),
            'availableTools' => Tool::count(),
            'totalChats' => Conversation::count(),
            'contacts' => Contact::count(),
            'integrations' => Integration::count(),
            'surveys' => Survey::count(),
            'pipelines' => Pipeline::count(),
        ]);
    }

    public function getActivity()
    {
        $activities = EventLog::with(['user', 'loggable'])
            ->orderBy('created_at', 'desc')
            ->take(10)
            ->get()
            ->map(function ($activity) {
                return [
                    'id' => $activity->id,
                    'type' => $activity->event_type,
                    'description' => $activity->description,
                    'status' => $activity->data['status'] ?? null,
                    'created_at' => $activity->created_at,
                    'user' => $activity->user ? $activity->user->name : 'System'
                ];
            });

        return response()->json($activities);
    }

    public function getUpcomingCronbots()
    {
        $cronbots = ScheduledCronbot::with('assistant')
            ->where('next_run_at', '>', Carbon::now())
            ->where('is_active', true)
            ->orderBy('next_run_at', 'asc')
            ->take(5)
            ->get()
            ->map(function ($cronbot) {
                return [
                    'id' => $cronbot->id,
                    'name' => $cronbot->name,
                    'assistant_name' => $cronbot->assistant?->name ?? 'N/A',
                    'prompt' => $cronbot->prompt,
                    'next_run_at' => $cronbot->next_run_at,
                    'is_active' => $cronbot->is_active,
                    'status' => $cronbot->is_active ? 'active' : 'paused',
                    'repeat_interval' => $cronbot->schedule ?? $cronbot->repeat_interval
                ];
            });

        return response()->json($cronbots);
    }

    public function adminOverview(Request $request)
    {
        $user = $request->user();
        if (!$user || (!$user->isAdmin() && $user->id !== 1)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $ws = [];
        try {
            $ws = app(BareWebsocketServerController::class)->status($request)->getData(true);
        } catch (\Throwable $e) {
            report($e);
        }

        $conversationRows = Conversation::with(['assistant', 'user'])
            ->latest('updated_at')
            ->limit(15)
            ->get();
        $tokenStats = Conversation::tokenStatsForIds($conversationRows->pluck('id'));
        $conversations = $conversationRows->map(function ($conversation) use ($tokenStats) {
                $usage = $tokenStats[$conversation->id] ?? ['messages' => 0, 'tokens' => 0];
                return [
                    'id' => $conversation->id,
                    'title' => $conversation->title,
                    'type' => $conversation->type,
                    'status' => $conversation->status,
                    'assistant_name' => $conversation->assistant?->name,
                    'user_name' => $conversation->user?->name,
                    'user_email' => $conversation->user?->email,
                    'updated_at' => $conversation->updated_at,
                    'messages' => $usage['messages'],
                    'tokens' => $usage['tokens'],
                ];
            });

        $cronbots = ScheduledCronbot::with(['assistant', 'user'])
            ->orderBy('next_run_at')
            ->limit(15)
            ->get();
        $cronbots->each->catchUpNextRun();
        $cronbots = $cronbots->map(function ($cronbot) {
                return [
                    'id' => $cronbot->id,
                    'name' => $cronbot->name,
                    'prompt' => $cronbot->prompt,
                    'next_run_at' => $cronbot->next_run_at,
                    'is_active' => $cronbot->is_active,
                    'assistant_name' => $cronbot->assistant?->name,
                    'user_name' => $cronbot->user?->name,
                ];
            });

        $queues = Queue::query()
            ->with(['user:id,name,email'])
            ->withCount('items')
            ->orderByDesc('last_run_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(function (Queue $queue) {
                return [
                    'id' => $queue->id,
                    'name' => $queue->name,
                    'email' => $queue->email,
                    'type' => $queue->type,
                    'type_label' => $queue->type_label,
                    'webhook_url' => $queue->webhook_url,
                    'source_label' => $queue->source_label,
                    'is_active' => (bool) $queue->is_active,
                    'items_count' => (int) $queue->items_count,
                    'last_run_at' => $queue->last_run_at,
                    'last_error' => $queue->last_error,
                    'user_name' => $queue->user?->name,
                    'user_email' => $queue->user?->email,
                ];
            });

        $users = User::with('roles')->latest()->limit(20)->get()->map(function ($row) {
            return [
                'id' => $row->id,
                'name' => $row->name,
                'email' => $row->email,
                'email_verified_at' => $row->email_verified_at,
                'phone_verified_at' => $row->phone_verified_at,
                'roles' => $row->roles->pluck('name'),
                'created_at' => $row->created_at,
            ];
        });

        $remotes = RemoteRichbot::query()->orderByDesc('last_seen')->limit(15)->get()->map(function ($richbot) {
            return [
                'id' => $richbot->id,
                'name' => $richbot->name,
                'status' => $this->getRichbotStatus($richbot),
                'last_seen' => $richbot->last_seen,
                'location' => $richbot->location,
            ];
        });

        $activity = EventLog::with('user')->latest()->limit(80)->get()
            ->groupBy(function ($activity) {
                return $activity->event_type.'|'.$activity->description.'|'.($activity->user_id ?? 0);
            })
            ->map(function ($group) {
                $activity = $group->first();

                return [
                    'id' => $activity->id,
                    'type' => $activity->event_type,
                    'description' => $activity->description,
                    'count' => $group->count(),
                    'user' => $activity->user?->name,
                    'created_at' => $activity->created_at,
                ];
            })
            ->take(20)
            ->values();

        return response()->json([
            'stats' => [
                'users' => User::count(),
                'assistants' => Assistant::count(),
                'conversations' => Conversation::count(),
                'conversation_tokens' => Conversation::tokenTotals()['tokens'],
                'active_cronbots' => ScheduledCronbot::where('is_active', true)->count(),
                'cronbots' => ScheduledCronbot::count(),
                'active_queues' => Queue::where('is_active', true)->count(),
                'queues' => Queue::count(),
                'tools' => Tool::count(),
                'contacts' => Contact::count(),
                'surveys' => Survey::count(),
                'integrations' => Integration::count(),
                'pipelines' => Pipeline::count(),
                'paths' => ConversationPath::count(),
                'remotes' => RemoteRichbot::count(),
                'pending_sql' => class_exists(SqlRequest::class) ? SqlRequest::where('status', 'pending')->count() : 0,
                'pending_cli' => class_exists(CliRequest::class) ? CliRequest::where('status', 'pending')->count() : 0,
            ],
            'websocket' => [
                'server' => (bool) ($ws['server']['running'] ?? false),
                'server_pid' => $ws['server']['pid'] ?? null,
                'relay_count' => is_array($ws['relays'] ?? null) ? count($ws['relays']) : 0,
                'supervised' => (bool) ($ws['supervisor']['managed'] ?? false),
                'keep_alive' => (bool) ($ws['supervisor']['keep_alive'] ?? false),
                'unit' => $ws['supervisor']['unit'] ?? null,
                'n_restarts' => $ws['supervisor']['n_restarts'] ?? 0,
            ],
            'users' => $users,
            'conversations' => $conversations,
            'cronbots' => $cronbots,
            'queues' => $queues,
            'remotes' => $remotes,
            'activity' => $activity,
        ]);
    }

    public function getRemoteRichbots()
    {
        try {


            $user = auth()->user();
            $richbots = RemoteRichbot::where('status','!=', 'inactive')
                ->when(! app(\App\Services\RemoteRichbotAccess::class)->isDeviceAdmin($user), fn ($q) => $q->where('user_id', $user?->id))
                ->orderBy('last_seen', 'desc')
                ->get()
                ->map(function ($richbot) {
                    return [
                        'id' => $richbot->id,
                        'name' => $richbot->name,
                        'status' => $this->getRichbotStatus($richbot),
                        'last_seen' => $richbot->last_seen ? Carbon::parse($richbot->last_seen)->format('Y-m-d H:i:s') : 'Never',
                        'location' => $richbot->location
                    ];
                });

            return response()->json($richbots);
        } catch (\Exception $e) {
            \Log::error('Error fetching remote richbots: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch remote richbots'], 500);
        }
    }

    private function getRichbotStatus($richbot)
    {
        if (!$richbot->last_seen) {
            return 'offline';
        }

        $lastSeen = Carbon::parse($richbot->last_seen);
        $now = Carbon::now();
        $minutesSinceLastSeen = $now->diffInMinutes($lastSeen);

        if ($minutesSinceLastSeen < 5) {
            return 'online';
        } elseif ($minutesSinceLastSeen < 15) {
            return 'idle';
        } else {
            return 'offline';
        }
    }
} 