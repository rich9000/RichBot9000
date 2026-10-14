<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\ScheduledCronbot;
use App\Models\Conversation;
use App\Services\ConversationPathTextRunner;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class RunCronbots extends Command
{
    protected $signature = 'cronbots:run 
                          {--list : List all active cronbots}
                          {--run-id= : Run a specific cronbot by ID}';
                          
    protected $description = 'Run scheduled cronbots. Use --list to see available cronbots or --run-id to run a specific one.';

    public function handle()
    {
        // Handle --list option
        if ($this->option('list')) {
            return $this->listCronbots();
        }

        $this->info('Starting cronbot execution...');

        $cronbots = $this->getCronbots();

        if ($cronbots->isEmpty()) {
            $this->info('No cronbots to run at this time.');
            return;
        }

        foreach ($cronbots as $cronbot) {
            $this->processCronbot($cronbot);
        }

        $this->info('Cronbot execution completed');
    }

    private function listCronbots()
    {
        $cronbots = ScheduledCronbot::with(['assistant', 'conversationPath'])
            ->where('is_active', true)
            ->get();

        if ($cronbots->isEmpty()) {
            $this->info('No active cronbots found.');
            return;
        }

        $this->table(
            ['ID', 'Type', 'Target', 'Prompt', 'Next Run', 'Repeat', 'Status'],
            $cronbots->map(function ($cronbot) {
                $spec = ConversationPathTextRunner::toolSpec($cronbot);
                $target = $cronbot->assistant->name
                    ?? $cronbot->conversationPath?->name
                    ?? ($spec['name'] ?: 'N/A');

                return [
                    'id' => $cronbot->id,
                    'type' => $cronbot->type ?: 'assistant',
                    'target' => $target,
                    'prompt' => \Str::limit($cronbot->prompt, 30),
                    'next_run' => $cronbot->next_run_at,
                    'repeat' => $cronbot->schedule ?: ($cronbot->is_repeating ? 'repeating' : 'one-time'),
                    'status' => $cronbot->is_active ? 'Active' : 'Inactive',
                ];
            })
        );
    }

    private function getCronbots()
    {
        $query = ScheduledCronbot::with(['assistant', 'conversationPath', 'user']);

        // If run-id is specified, get only that cronbot
        if ($runId = $this->option('run-id')) {
            return $query->where('id', $runId)->get();
        }

        // Otherwise get all due cronbots
        return $query->where('is_active', true)
            ->where(function($query) {
                $query->where('next_run_at', '<=', Carbon::now())
                      ->where(function($q) {
                          $q->whereNull('end_at')
                            ->orWhere('end_at', '>', Carbon::now());
                      });
            })
            ->get();
    }

    private function processCronbot($cronbot)
    {
        $this->info("Processing cronbot ID: {$cronbot->id}");
        $conversation = null;

        try {
            if ($cronbot->type === 'playbook') {
                $this->runPlaybookCronbot($cronbot);

                return;
            }
            $runner = app(ConversationPathTextRunner::class);
            $isPath = $cronbot->type === 'conversation_path' || $cronbot->conversation_path_id;
            $isTool = $cronbot->type === 'tool' || ConversationPathTextRunner::toolSpec($cronbot)['name'] !== '';

            if ($isPath) {
                $conversation = $runner->runCronbot($cronbot);
            } elseif ($isTool && $cronbot->type !== 'assistant') {
                $conversation = $runner->runToolCronbot($cronbot);
            } else {
                $conversation = $runner->runAssistantCronbot($cronbot);
            }

            Log::info('Cronbot completed: ' . $cronbot->id, [
                'conversation_id' => $conversation->id,
            ]);

            $cronbot->last_run_at = now();
            if ($cronbot->is_repeating) {
                if ($cronbot->schedule) {
                    $next = (new \Cron\CronExpression($cronbot->schedule))->getNextRunDate();
                    if (!$this->option('run-id') || optional($cronbot->next_run_at)->isPast()) {
                        $cronbot->next_run_at = $next;
                    }
                } elseif (!$this->option('run-id')) {
                    $cronbot->next_run_at = $this->calculateNextRun($cronbot);
                }
            } elseif (!$this->option('run-id')) {
                $cronbot->is_active = false;
                $cronbot->status = 'paused';
            }
            $this->storeResult($cronbot, [
                'ok' => true,
                'conversation_id' => $conversation->id,
                'at' => now()->toIso8601String(),
            ]);
        } catch (\Exception $e) {
            $this->error("Error processing cronbot {$cronbot->id}: " . $e->getMessage());
            Log::error("Cronbot {$cronbot->id} failed: " . $e->getMessage());

            if ($conversation) {
                $conversation->addMessage('system', 'Error: ' . $e->getMessage());
            }

            $cronbot->last_run_at = now();
            $this->storeResult($cronbot, [
                'ok' => false,
                'error' => $e->getMessage(),
                'conversation_id' => $conversation?->id,
                'at' => now()->toIso8601String(),
            ]);
        }
    }

    private function runPlaybookCronbot(ScheduledCronbot $cronbot): void
    {
        $meta = is_array($cronbot->scheduling_metadata) ? $cronbot->scheduling_metadata : [];
        $slug = trim((string) ($meta['playbook'] ?? ''));
        $user = $cronbot->user;
        if (! $user || $slug === '' || ! $cronbot->assistant_id) {
            throw new \RuntimeException('Playbook CronBot needs a user, an assistant, and a playbook.');
        }
        $goal = trim((string) ($cronbot->prompt ?: $cronbot->name));
        $result = app(\App\Services\AiJobService::class)->runPlaybook($user, [
            'playbook' => $slug,
            'goal' => $goal,
            'facts' => ['item' => $cronbot->prompt],
            'assistant_id' => $cronbot->assistant_id,
        ], null, [
            'kind' => 'cronbot',
            'id' => $cronbot->id,
        ]);
        if (! ($result['success'] ?? false)) {
            throw new \RuntimeException($result['error'] ?? 'Playbook did not start.');
        }
        $data = $result['data'] ?? [];
        $cronbot->last_run_at = now();
        if ($cronbot->is_repeating) {
            if ($cronbot->schedule) {
                $next = (new \Cron\CronExpression($cronbot->schedule))->getNextRunDate();
                if (! $this->option('run-id') || optional($cronbot->next_run_at)->isPast()) {
                    $cronbot->next_run_at = $next;
                }
            } elseif (! $this->option('run-id')) {
                $cronbot->next_run_at = $this->calculateNextRun($cronbot);
            }
        } elseif (! $this->option('run-id')) {
            $cronbot->is_active = false;
            $cronbot->status = 'paused';
        }
        $this->storeResult($cronbot, [
            'ok' => true,
            'job_id' => $data['job_id'] ?? null,
            'playbook_id' => $data['playbook_id'] ?? null,
            'conversation_id' => $data['conversation_id'] ?? null,
            'at' => now()->toIso8601String(),
        ]);
        Log::info('Cronbot playbook started: '.$cronbot->id, [
            'job_id' => $data['job_id'] ?? null,
        ]);
    }

    private function storeResult(ScheduledCronbot $cronbot, array $result)
    {
        $meta = $cronbot->scheduling_metadata;
        if (!is_array($meta)) {
            $meta = [];
        }
        $meta['last_result'] = $result;
        $cronbot->scheduling_metadata = $meta;
        $cronbot->save();
    }

    private function calculateNextRun(ScheduledCronbot $cronbot)
    {
        $current = Carbon::parse($cronbot->next_run_at);
        
        switch ($cronbot->repeat_interval) {
            case 'hourly':
                return $current->addHour();
            case 'twice_daily':
                return $current->addHours(12);
            case 'daily':
                return $current->addDay();
            case 'weekly':
                return $current->addWeek();
            case 'monthly':
                return $current->addMonth();
            default: 
                return null;
        }
    }
} 


