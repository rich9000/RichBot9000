<?php


namespace App\Http\Controllers;

use App\Models\ScheduledCronbot;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;


class ScheduledCronbotController extends Controller
{
    /**
     * Display a listing of the scheduled cronbots.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        // Get all cronbots for the authenticated user
        $cronbots = ScheduledCronbot::where('user_id', $user->id)
            ->with(['assistant:id,name', 'conversationPath:id,name'])
            ->orderByDesc('id')
            ->get();

        $cronbots->each->catchUpNextRun();
        $cronbots->each(function (ScheduledCronbot $row) {
            $spec = \App\Services\ConversationPathTextRunner::toolSpec($row);
            $row->setAttribute('tool_name', $spec['name'] ?: null);
            $row->setAttribute('tool_arguments', $spec['arguments'] ?: null);
        });

        return response()->json($cronbots, 200);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'type' => 'required|in:assistant,conversation_path,tool,playbook',
            'prompt' => 'nullable|string',
            'playbook' => 'required_if:type,playbook|nullable|string',
            'assistant_id' => 'required_if:type,assistant,playbook|nullable|exists:assistants,id',
            'conversation_path_id' => 'required_if:type,conversation_path|nullable|exists:conversation_paths,id',
            'tool_name' => 'required_if:type,tool|nullable|string',
            'tool_arguments' => 'nullable',
            'tools' => 'nullable|array',
            'tools.*.id' => 'required|exists:tools,id',
            'tools.*.name' => 'required|string',
            'tools.*.parameters' => 'nullable|array',
            'is_repeating' => 'required|boolean',
            'is_active' => 'boolean',
            'schedule' => 'nullable|string',
            'next_run_at' => 'required|date',
            'end_at' => 'nullable|date|after:next_run_at',
            'scheduling_metadata' => 'nullable|array',
            'fail_tool_id' => 'nullable|exists:tools,id',
            'success_tool_id' => 'nullable|exists:tools,id',
            'pause_tool_id' => 'nullable|exists:tools,id',
        ]);

        if ($validated['type'] === 'assistant' && empty($validated['prompt'])) {
            return response()->json(['message' => 'A prompt is required for assistant CronBots.'], 422);
        }

        $user = $request->user();
        $tools = $validated['tools'] ?? [];
        $prompt = $validated['prompt'] ?? '';
        if ($validated['type'] === 'tool') {
            $resolved = $this->resolveScheduledTool($user, $validated['tool_name'] ?? ($tools[0]['name'] ?? null), $validated['tool_arguments'] ?? ($tools[0]['arguments'] ?? ($tools[0]['parameters'] ?? [])));
            if (! $resolved['ok']) {
                return response()->json(['message' => $resolved['error']], 422);
            }
            $tools = $resolved['tools'];
            if ($prompt === '') {
                $prompt = 'Run scheduled tool '.$tools[0]['name'].'.';
            }
        }

        $meta = $validated['scheduling_metadata'] ?? [];
        if ($validated['type'] === 'playbook') {
            $meta['playbook'] = $validated['playbook'];
        }

        $cronbot = ScheduledCronbot::create([
            'user_id' => $user->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'type' => $validated['type'],
            'assistant_id' => in_array($validated['type'], ['assistant', 'playbook'], true) ? $validated['assistant_id'] : null,
            'conversation_path_id' => $validated['type'] === 'conversation_path' ? $validated['conversation_path_id'] : null,
            'prompt' => $prompt,
            'tools' => $tools,
            'is_repeating' => $validated['is_repeating'],
            'schedule' => $validated['schedule'] ?? null,
            'scheduling_metadata' => $meta ?: null,
            'next_run_at' => $validated['next_run_at'],
            'end_at' => $validated['end_at'] ?? null,
            'fail_tool_id' => $validated['fail_tool_id'] ?? null,
            'success_tool_id' => $validated['success_tool_id'] ?? null,
            'pause_tool_id' => $validated['pause_tool_id'] ?? null,
            'is_active' => false,
            'status' => 'paused',
        ]);

        return response()->json($cronbot, 201);
    }


    /**
     * Display the specified scheduled cronbot.
     */
    public function show(Request $request, ScheduledCronbot $scheduled_cronbot)
    {
        $this->assertCanAccess($request, $scheduled_cronbot);

        $scheduled_cronbot->load(['assistant:id,name', 'conversationPath:id,name']);

        $runs = $scheduled_cronbot->runs()
            ->with(['assistant:id,name'])
            ->limit(40)
            ->get()
            ->map(function ($conversation) {
                $last = $conversation->messages()
                    ->whereIn('role', ['assistant', 'user', 'system'])
                    ->latest()
                    ->first();

                return [
                    'id' => $conversation->id,
                    'title' => $conversation->title,
                    'status' => $conversation->status,
                    'assistant_name' => $conversation->assistant?->name,
                    'created_at' => $conversation->created_at,
                    'updated_at' => $conversation->updated_at,
                    'last_message' => $last ? [
                        'role' => $last->role,
                        'content' => $last->content,
                    ] : null,
                ];
            });

        $payload = $scheduled_cronbot->toArray();
        $spec = \App\Services\ConversationPathTextRunner::toolSpec($scheduled_cronbot);
        $payload['tool_name'] = $spec['name'] ?: null;
        $payload['tool_arguments'] = $spec['arguments'] ?: null;
        $payload['last_result'] = $scheduled_cronbot->scheduling_metadata['last_result'] ?? null;
        $payload['playbook'] = $scheduled_cronbot->scheduling_metadata['playbook'] ?? null;
        $payload['runs'] = $runs;

        return response()->json($payload, 200);
    }

    /**
     * Update the specified scheduled cronbot.
     */
    public function update(Request $request, ScheduledCronbot $scheduled_cronbot)
    {
        $this->assertCanAccess($request, $scheduled_cronbot);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'type' => 'sometimes|in:assistant,conversation_path,tool,playbook',
            'playbook' => 'nullable|string',
            'prompt' => 'nullable|string',
            'assistant_id' => 'nullable|exists:assistants,id',
            'conversation_path_id' => 'nullable|exists:conversation_paths,id',
            'tool_name' => 'nullable|string',
            'tool_arguments' => 'nullable',
            'tools' => 'nullable|array',
            'is_repeating' => 'sometimes|required|boolean',
            'is_active' => 'boolean',
            'schedule' => 'nullable|string',
            'next_run_at' => 'sometimes|required|date',
            'end_at' => 'nullable|date|after:next_run_at',
            'scheduling_metadata' => 'nullable|array',
            'fail_tool_id' => 'nullable|exists:tools,id',
            'success_tool_id' => 'nullable|exists:tools,id',
            'pause_tool_id' => 'nullable|exists:tools,id',
            'status' => 'nullable|string',
        ]);

        if (array_key_exists('is_active', $validated)) {
            $validated['status'] = $validated['is_active'] ? 'active' : 'paused';
        }

        $type = $validated['type'] ?? $scheduled_cronbot->type;
        if ($type === 'assistant') {
            $validated['conversation_path_id'] = null;
            if (array_key_exists('type', $validated) || array_key_exists('assistant_id', $validated)) {
                $validated['tools'] = null;
            }
        }
        if ($type === 'conversation_path') {
            $validated['assistant_id'] = null;
            if (array_key_exists('type', $validated) || array_key_exists('conversation_path_id', $validated)) {
                $validated['tools'] = null;
            }
        }
        if ($type === 'playbook') {
            $validated['conversation_path_id'] = null;
            $validated['tools'] = null;
            $meta = $scheduled_cronbot->scheduling_metadata;
            if (! is_array($meta)) {
                $meta = [];
            }
            if (array_key_exists('playbook', $validated) && $validated['playbook']) {
                $meta['playbook'] = $validated['playbook'];
            }
            $validated['scheduling_metadata'] = $meta;
        }
        if ($type === 'tool') {
            $validated['assistant_id'] = null;
            $validated['conversation_path_id'] = null;
            $toolName = $request->input('tool_name');
            if ($toolName || $request->exists('tool_arguments') || $request->exists('tools')) {
                $resolved = $this->resolveScheduledTool($request->user(), $toolName ?: ($scheduled_cronbot->tools[0]['name'] ?? null), $request->input('tool_arguments', $request->input('tools')));
                if (! $resolved['ok']) {
                    return response()->json(['message' => $resolved['error']], 422);
                }
                $validated['tools'] = $resolved['tools'];
                if (($validated['prompt'] ?? '') === '' && ! $scheduled_cronbot->prompt) {
                    $validated['prompt'] = 'Run scheduled tool '.$resolved['tools'][0]['name'].'.';
                }
            }
        }
        unset($validated['tool_name'], $validated['tool_arguments'], $validated['playbook']);

        $scheduled_cronbot->update($validated);

        return response()->json($scheduled_cronbot->fresh()->load(['assistant:id,name', 'conversationPath:id,name']), 200);
    }


    /**
     * Remove the specified scheduled cronbot.
     */
    public function destroy(Request $request, ScheduledCronbot $scheduledCronbot)
    {
        $this->assertCanAccess($request, $scheduledCronbot);

        $scheduledCronbot->delete();

        return response()->json(['message' => 'Cronbot deleted successfully.'], 200);
    }

    /**
     * Manually trigger a cronbot for testing or execution.
     */
    public function trigger(Request $request, ScheduledCronbot $scheduledCronbot)
    {
        $this->assertCanAccess($request, $scheduledCronbot);

        $result = $this->executeCronbot($scheduledCronbot);

        return response()->json([
            'message' => 'Cronbot triggered successfully.',
            'result' => $result,
        ], 200);
    }

    /**
     * Execute the logic for a scheduled cronbot.
     */
    protected function executeCronbot(ScheduledCronbot $cronbot)
    {
        Log::info('Executing cronbot ID: ' . $cronbot->id);
        
        try {
            // Get the base path of the Laravel application
            $basePath = base_path();
            
            // Run the actual cronbot command with the specific ID using exec()
            $command = "cd {$basePath} && php artisan cronbots:run --run-id={$cronbot->id}";
            
            // Execute the command and capture output
            $output = [];
            $returnCode = 0;
            
            exec($command . " 2>&1", $output, $returnCode);
            
            $outputString = implode("\n", $output);
            Log::info('Cronbot command output: ' . $outputString);
            
            if ($returnCode === 0) {
                return [
                    'success' => true,
                    'response' => 'Cronbot executed successfully',
                    'output' => $outputString,
                    'command' => $command,
                    'return_code' => $returnCode
                ];
            } else {
                Log::error('Cronbot command failed with return code: ' . $returnCode);
                return [
                    'success' => false,
                    'response' => 'Cronbot execution failed',
                    'output' => $outputString,
                    'command' => $command,
                    'return_code' => $returnCode
                ];
            }
            
        } catch (\Exception $e) {
            Log::error('Error executing cronbot: ' . $e->getMessage());
            return [
                'success' => false,
                'response' => 'Error executing cronbot: ' . $e->getMessage(),
                'error' => $e->getMessage()
            ];
        }
    }

    protected function resolveScheduledTool($user, $toolName, $args): array
    {
        $tool = \App\Models\Tool::query()
            ->where(function ($query) use ($toolName) {
                $query->where('name', $toolName)
                    ->orWhere('executor_method', $toolName);
            })
            ->first();
        if (! $tool || ! \App\Services\Tools\CatalogAccess::mayInvokeTool($user, $tool)) {
            return ['ok' => false, 'error' => 'That tool is not available to schedule.'];
        }
        if (is_string($args) && $args !== '') {
            $decoded = json_decode($args, true);
            $args = is_array($decoded) ? $decoded : [];
        }
        if (is_array($args) && isset($args[0]['name'])) {
            $args = $args[0]['arguments'] ?? ($args[0]['parameters'] ?? []);
        }
        if (! is_array($args)) {
            $args = [];
        }

        return ['ok' => true, 'tools' => [['name' => $tool->name, 'arguments' => $args]]];
    }

    protected function assertCanAccess(Request $request, ScheduledCronbot $cronbot): void
    {
        $user = $request->user();
        if (!$user) {
            abort(401);
        }
        if ((int) $cronbot->user_id === (int) $user->id) {
            return;
        }
        if ($user->isAdmin() || (int) $user->id === 1) {
            return;
        }
        abort(403, 'This CronBot belongs to another account.');
    }

    protected function generateCronExpression($repeatInterval, $startTime)
    {
        $time = Carbon::parse($startTime); // Use Carbon to handle date parsing

        switch ($repeatInterval) {
            case 'hourly':
                return sprintf('%d * * * *', $time->minute);
            case 'twice_daily':
                return sprintf('%d 0,12 * * *', $time->minute);
            case 'daily':
                return sprintf('%d %d * * *', $time->minute, $time->hour);
            case 'weekly':
                return sprintf('%d %d * * %d', $time->minute, $time->hour, $time->dayOfWeek);
            case 'monthly':
                return sprintf('%d %d %d * *', $time->minute, $time->hour, $time->day);
            default:
                throw new InvalidArgumentException('Invalid repeat interval.');
        }
    }
}
