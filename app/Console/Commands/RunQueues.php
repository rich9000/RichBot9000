<?php

namespace App\Console\Commands;

use App\Models\Queue;
use App\Services\EmailQueueProcessor;
use App\Services\MailPortalService;
use Illuminate\Console\Command;
use Throwable;

class RunQueues extends Command
{
    protected $signature = 'queues:run
                            {--queue-id= : Process one next message on this queue, even if paused}
                            {--limit=5 : Max messages per active queue}';

    protected $description = 'Process queues. Active email queues poll new mail; active webhook queues process pending POSTs; --queue-id steps one item.';

    public function handle(EmailQueueProcessor $processor): int
    {
        $queueId = $this->option('queue-id');
        if ($queueId) {
            $queue = Queue::query()->find($queueId);
            if (! $queue) {
                $this->error('Queue not found.');

                return self::FAILURE;
            }
            try {
                $item = $processor->processNext($queue);
                if (! $item) {
                    $empty = $queue->isWebhook() ? 'No pending webhooks for queue ' : 'No new mail for queue ';
                    $this->info($empty.$queue->id.'.');

                    return self::SUCCESS;
                }
                $this->info('Processed item '.$item->id.' ('.$item->status.')');

                return self::SUCCESS;
            } catch (Throwable $e) {
                $queue->last_error = MailPortalService::redactSecrets($e->getMessage());
                $queue->last_run_at = now();
                $queue->save();
                $this->error(MailPortalService::redactSecrets($e->getMessage()));

                return self::FAILURE;
            }
        }

        $queues = Queue::query()->where('is_active', true)->orderBy('id')->get();
        if ($queues->isEmpty()) {
            $this->info('No active queues.');

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        foreach ($queues as $queue) {
            $this->info('Queue '.$queue->id.' '.$queue->name);
            try {
                $items = $processor->processActive($queue, $limit);
                $this->info('  processed '.count($items));
            } catch (Throwable $e) {
                $queue->last_error = MailPortalService::redactSecrets($e->getMessage());
                $queue->last_run_at = now();
                $queue->save();
                $this->error('  '.MailPortalService::redactSecrets($e->getMessage()));
            }
        }

        return self::SUCCESS;
    }
}
