<?php

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Models\User;
use App\Services\AiJobService;
use App\Services\AssistantChatService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RunAiJob extends Command
{
    protected $signature = 'ai-jobs:run {conversation : Conversation id that holds the job}';

    protected $description = 'Run the open step of a headless playbook job until it waits, fails, or finishes.';

    public function handle(AiJobService $jobs, AssistantChatService $chat): int
    {
        $conversation = Conversation::find($this->argument('conversation'));
        if (! $conversation) {
            $this->error('Conversation not found.');

            return self::FAILURE;
        }

        $job = $jobs->forConversation($conversation);
        if (! $job || ! $jobs->wantsContinue($conversation)) {
            $this->info('Nothing to run.');

            return self::SUCCESS;
        }

        $lock = Cache::lock('ai-job-run:'.$job->id, 900);
        if (! $lock->get()) {
            $this->info('Job '.$job->id.' is already running.');

            return self::SUCCESS;
        }

        try {
            $assistant = $jobs->continueAssistant($conversation);
            $user = $job->user ?: User::find($job->user_id);
            if (! $assistant || ! $user) {
                $this->error('Job '.$job->id.' has no assistant or user.');

                return self::FAILURE;
            }

            if (! $conversation->messages()->where('role', 'user')->exists()) {
                $conversation->addMessage('user', (string) $job->goal);
            }
            $jobs->injectBrief($conversation);
            $conversation->refresh();

            $chat->runTurn($conversation, $assistant, $user);

            $job->refresh();
            $this->info('Job '.$job->id.' is '.$job->status.'.');
        } catch (\Throwable $e) {
            Log::error('[ai-jobs:run] Turn failed', [
                'conversation_id' => $conversation->id,
                'job_id' => $job->id,
                'error' => $e->getMessage(),
            ]);
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
