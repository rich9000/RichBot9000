<?php

namespace App\Services;

use App\Models\AiPlaybook;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\ConversationPath;
use App\Models\Queue;
use App\Models\QueueItem;
use Carbon\Carbon;
use Illuminate\Http\Request;
use RuntimeException;

class EmailQueueProcessor
{
    public function __construct(
        private MailPortalService $mail,
        private ConversationPathTextRunner $runner,
        private QueueWebhookResponder $webhookResponder,
    ) {
    }

    /**
     * Process up to $limit new messages. Used when the queue is on.
     *
     * @return array<int, QueueItem>
     */
    public function processActive(Queue $queue, int $limit = 5): array
    {
        return $this->process($queue, $limit);
    }

    public function processNext(Queue $queue): ?QueueItem
    {
        $items = $this->process($queue, 1);

        return $items[0] ?? null;
    }

    /**
     * @return array<int, QueueItem>
     */
    public function process(Queue $queue, int $limit = 5): array
    {
        $queue->last_run_at = now();
        $queue->last_error = null;
        $queue->save();
        $queue->loadMissing('user');

        if ($queue->isWebhook()) {
            return $this->processPendingWebhookItems($queue, $limit);
        }

        $messages = $this->nextMessages($queue, $limit);
        $items = [];
        foreach ($messages as $message) {
            $items[] = $this->processMessage($queue, $message);
        }

        return $items;
    }

    public function ingestWebhook(Queue $queue, Request $request, bool $processNow = false): QueueItem
    {
        if (! $queue->isWebhook()) {
            throw new RuntimeException('This queue does not accept webhooks.');
        }
        $queue->loadMissing('user');
        $payload = $this->requestPayload($request);
        $externalId = $this->webhookExternalId($request, $payload);
        $shouldProcess = $processNow || $queue->is_active;
        $existing = QueueItem::query()
            ->where('queue_id', $queue->id)
            ->where('external_id', $externalId)
            ->first();
        if ($existing) {
            return $this->maybeProcessWebhookItem($queue, $existing, $shouldProcess);
        }

        try {
            $item = QueueItem::create([
                'queue_id' => $queue->id,
                'external_id' => $externalId,
                'from_address' => mb_substr($this->webhookFrom($request, $payload), 0, 250),
                'subject' => mb_substr($this->webhookSubject($payload), 0, 250),
                'received_at' => now(),
                'status' => 'pending',
                'payload' => $payload,
                'step_results' => [],
            ]);
        } catch (\Throwable $e) {
            $existing = QueueItem::query()
                ->where('queue_id', $queue->id)
                ->where('external_id', $externalId)
                ->first();
            if ($existing) {
                return $this->maybeProcessWebhookItem($queue, $existing, $shouldProcess);
            }
            throw $e;
        }

        return $this->maybeProcessWebhookItem($queue, $item, $shouldProcess);
    }

    private function maybeProcessWebhookItem(Queue $queue, QueueItem $item, bool $shouldProcess): QueueItem
    {
        if (! $shouldProcess || $item->status !== 'pending') {
            return $item;
        }
        $queue->last_run_at = now();
        $queue->last_error = null;
        $queue->save();

        return $this->claimAndProcess($queue, $item) ?: $item;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function nextMessages(Queue $queue, int $limit): array
    {
        $password = $queue->decryptedPassword();
        if ($password === '') {
            throw new RuntimeException('This queue has no mailbox password.');
        }
        $listed = $this->mail->listMessages($queue->email, $password, 50);
        $seenIds = QueueItem::query()
            ->where('queue_id', $queue->id)
            ->pluck('external_id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $candidates = [];
        foreach ($listed as $row) {
            $id = $this->messageId($row);
            if ($id === '' || in_array($id, $seenIds, true)) {
                continue;
            }
            $candidates[] = $row;
        }
        $unseen = array_values(array_filter($candidates, function (array $row) {
            return ($row['seen'] ?? null) === false;
        }));
        $pool = $unseen ?: $candidates;
        usort($pool, function (array $a, array $b) {
            return $this->messageTime($a) <=> $this->messageTime($b);
        });

        return array_slice($pool, 0, max(1, $limit));
    }

    /**
     * @param  array<string, mixed>  $listed
     */
    private function processMessage(Queue $queue, array $listed): QueueItem
    {
        $id = $this->messageId($listed);
        $full = $listed;
        $password = $queue->decryptedPassword();
        try {
            if ($id !== '' && (! ($listed['body'] ?? null) || trim((string) $listed['body']) === '')) {
                $full = $this->mail->getMessage($queue->email, $password, $id);
            }
        } catch (\Throwable $e) {
            // Keep the list payload if IMAP get fails.
        }

        $emailContext = $this->emailContext($full);
        $item = QueueItem::create([
            'queue_id' => $queue->id,
            'external_id' => $id !== '' ? $id : uniqid('msg-', true),
            'from_address' => mb_substr($this->fromAddress($full), 0, 250),
            'subject' => mb_substr((string) ($full['subject'] ?? $listed['subject'] ?? ''), 0, 250),
            'received_at' => $this->receivedAt($full) ?: $this->receivedAt($listed),
            'status' => 'processed',
            'step_results' => [],
        ]);

        return $this->runSteps($queue, $item, $emailContext, 'email_queue');
    }

    /**
     * @return array<int, QueueItem>
     */
    private function processPendingWebhookItems(Queue $queue, int $limit): array
    {
        $pending = QueueItem::query()
            ->where('queue_id', $queue->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
        $items = [];
        foreach ($pending as $item) {
            $processed = $this->claimAndProcess($queue, $item);
            if ($processed) {
                $items[] = $processed;
            }
        }

        return $items;
    }

    private function claimAndProcess(Queue $queue, QueueItem $item): ?QueueItem
    {
        $claimed = QueueItem::query()
            ->where('id', $item->id)
            ->where('status', 'pending')
            ->update(['status' => 'processing']);
        if (! $claimed) {
            return $item->fresh();
        }
        $item->status = 'processing';

        return $this->runSteps($queue, $item, $this->webhookContext($item), 'webhook_queue');
    }

    private function runSteps(Queue $queue, QueueItem $item, string $sourceContext, string $conversationType): QueueItem
    {
        if ($queue->playbook_id) {
            return $this->runPlaybookItem($queue, $item, $sourceContext, $conversationType);
        }

        $priorReplies = [];
        $stepResults = [];
        $lastConversationId = null;
        $lastResult = null;
        $failed = false;
        $error = null;

        foreach ($queue->normalizedSteps() as $step) {
            $prompt = $this->stepPrompt($step, $sourceContext, $priorReplies);
            $label = 'Step '.($step['index'] + 1);
            try {
                $conversation = $this->runStep($queue, $step, $prompt, $item, $conversationType)->load('assistant');
                $reply = $this->lastAssistantText($conversation);
                $assistantName = $conversation->assistant?->name ?: $label;
                $priorReplies[] = [
                    'name' => $assistantName,
                    'text' => $reply,
                ];
                $lastConversationId = $conversation->id;
                $lastResult = $reply;
                $stepResults[] = [
                    'step' => $step['index'] + 1,
                    'handler' => $step['handler'],
                    'assistant_id' => $step['assistant_id'],
                    'conversation_path_id' => $step['conversation_path_id'],
                    'conversation_id' => $conversation->id,
                    'result_text' => $reply,
                    'status' => 'processed',
                    'error' => null,
                    'build_context' => $step['build_context'],
                ];
            } catch (\Throwable $e) {
                $failed = true;
                $error = $e->getMessage();
                $stepResults[] = [
                    'step' => $step['index'] + 1,
                    'handler' => $step['handler'],
                    'assistant_id' => $step['assistant_id'],
                    'conversation_path_id' => $step['conversation_path_id'],
                    'conversation_id' => null,
                    'result_text' => null,
                    'status' => 'failed',
                    'error' => $error,
                    'build_context' => $step['build_context'],
                ];
                break;
            }
        }

        $item->update([
            'status' => $failed ? 'failed' : 'processed',
            'conversation_id' => $lastConversationId,
            'result_text' => $lastResult,
            'step_results' => $stepResults,
            'error' => $error,
        ]);

        if ($failed) {
            $queue->last_error = $error;
            $queue->save();
        }

        $item = $item->fresh();
        if ($conversationType === 'webhook_queue' && $item) {
            $item = $this->webhookResponder->deliver($item, $queue);
        }

        return $item;
    }

    private function runPlaybookItem(Queue $queue, QueueItem $item, string $sourceContext, string $conversationType): QueueItem
    {
        $playbook = AiPlaybook::query()->find($queue->playbook_id);
        $assistant = Assistant::query()->find($queue->playbook_assistant_id);
        $user = $queue->user;
        if (! $playbook || ! $playbook->is_active) {
            return $this->finishPlaybookItem($queue, $item, null, 'Pick an active playbook.', true);
        }
        if (! $assistant || ! $user) {
            return $this->finishPlaybookItem($queue, $item, null, 'Pick an assistant to run this playbook.', true);
        }
        $goal = trim($queue->name.' '.($item->subject ?: ''));
        if ($goal === '') {
            $goal = 'Process this queue item.';
        }
        $result = app(AiJobService::class)->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => $goal,
            'facts' => [
                'item' => $sourceContext,
                'subject' => $item->subject,
                'from' => $item->from_address,
                'external_id' => $item->external_id,
            ],
            'assistant_id' => $assistant->id,
        ], null, ['kind' => 'queue', 'id' => $item->id, 'queue_id' => $queue->id]);
        if (! ($result['success'] ?? false)) {
            return $this->finishPlaybookItem($queue, $item, null, $result['error'] ?? 'Playbook did not start.', true);
        }
        $data = $result['data'] ?? [];
        $conversationId = $data['conversation_id'] ?? null;
        $jobId = $data['job_id'] ?? null;

        return $this->finishPlaybookItem($queue, $item, [
            'step' => 1,
            'handler' => 'playbook',
            'assistant_id' => $assistant->id,
            'conversation_path_id' => null,
            'playbook_id' => $playbook->id,
            'job_id' => $jobId,
            'conversation_id' => $conversationId,
            'result_text' => $jobId ? 'Playbook started. Job '.$jobId.'.' : 'Playbook started.',
            'status' => 'processed',
            'error' => null,
            'build_context' => false,
        ], null, false, $conversationType);
    }

    /**
     * @param  array<string, mixed>|null  $stepResult
     */
    private function finishPlaybookItem(Queue $queue, QueueItem $item, ?array $stepResult, ?string $error, bool $failed, string $conversationType = 'webhook_queue'): QueueItem
    {
        $item->update([
            'status' => $failed ? 'failed' : 'processed',
            'conversation_id' => $stepResult['conversation_id'] ?? null,
            'result_text' => $stepResult['result_text'] ?? null,
            'step_results' => $stepResult ? [$stepResult] : [],
            'error' => $error,
        ]);
        if ($failed) {
            $queue->last_error = $error;
            $queue->save();
        }
        $item = $item->fresh();
        if ($conversationType === 'webhook_queue' && $item) {
            $item = $this->webhookResponder->deliver($item, $queue);
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<int, array{name:string,text:?string}>  $priorReplies
     */
    private function stepPrompt(array $step, string $sourceContext, array $priorReplies): string
    {
        $parts = [];
        $prompt = trim((string) ($step['prompt'] ?? ''));
        if ($prompt !== '') {
            $parts[] = $prompt;
        }
        $parts[] = $sourceContext;
        if (! empty($step['build_context']) && $priorReplies) {
            $history = [];
            foreach ($priorReplies as $prior) {
                $text = trim((string) ($prior['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $history[] = ($prior['name'] ?? 'Previous assistant')." said:\n".$text;
            }
            if ($history) {
                $parts[] = implode("\n\n", $history);
            }
        }

        return implode("\n\n---\n\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $step
     */
    private function runStep(Queue $queue, array $step, string $prompt, QueueItem $item, string $conversationType): Conversation
    {
        $title = trim(($queue->name ?: 'Queue').' · '.($item->subject ?: $item->external_id));
        $pathState = [
            'queue_id' => $queue->id,
            'queue_item_id' => $item->id,
            'external_id' => $item->external_id,
            'step' => $step['index'] + 1,
        ];
        $options = [
            'title' => $title,
            'type' => $conversationType,
            'path_state' => $pathState,
        ];

        if ($step['handler'] === 'conversation_path') {
            $path = ConversationPath::query()->find($step['conversation_path_id']);
            if (! $path) {
                throw new RuntimeException('Conversation path not found for step '.($step['index'] + 1).'.');
            }

            return $this->runner->runPathOnce($queue->user, $path, $prompt, $options);
        }

        $assistant = Assistant::query()->find($step['assistant_id']);
        if (! $assistant) {
            throw new RuntimeException('Assistant not found for step '.($step['index'] + 1).'.');
        }

        return $this->runner->runAssistantOnce($queue->user, $assistant, $prompt, $options);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function emailContext(array $message): string
    {
        $from = $this->fromAddress($message) ?: 'unknown';
        $subject = (string) ($message['subject'] ?? '(no subject)');
        $date = (string) ($message['date'] ?? '');
        $body = trim((string) ($message['body'] ?? $message['snippet'] ?? ''));
        if ($body === '' && is_array($message['raw'] ?? null)) {
            $body = trim((string) ($message['raw']['body'] ?? $message['raw']['text'] ?? ''));
        }

        return "From: {$from}\nSubject: {$subject}\nDate: {$date}\n\n".$body;
    }

    private function webhookContext(QueueItem $item): string
    {
        $payload = is_array($item->payload) ? $item->payload : [];
        $body = array_key_exists('body', $payload) ? $payload['body'] : $payload;
        if (is_string($body)) {
            $encoded = $body;
        } else {
            $encoded = json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        }
        $encoded = $this->truncate($encoded);
        $from = $item->from_address ?: 'unknown';
        $subject = $item->subject ?: 'Webhook';
        $received = optional($item->received_at)->toIso8601String() ?: '';
        $contentType = (string) ($payload['content_type'] ?? '');
        $query = $payload['query'] ?? null;
        $queryLine = '';
        if (is_array($query) && $query) {
            $queryLine = "\nQuery: ".$this->truncate(json_encode($query, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
        }

        return "Webhook POST\nFrom: {$from}\nSubject: {$subject}\nReceived: {$received}\nContent-Type: {$contentType}{$queryLine}\n\n".$encoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestPayload(Request $request): array
    {
        $contentType = (string) $request->header('Content-Type', '');
        $raw = (string) $request->getContent();
        $body = null;
        if ($request->isJson()) {
            $json = $request->json()->all();
            $body = $json !== [] ? $json : (json_decode($raw, true) ?: $raw);
        } elseif ($request->isMethod('POST') && $request->request->count()) {
            $body = $request->request->all();
        } else {
            $decoded = json_decode($raw, true);
            $body = json_last_error() === JSON_ERROR_NONE ? $decoded : $this->truncate($raw);
        }
        if (is_string($body)) {
            $body = $this->truncate($body);
        }

        return [
            'ip' => $request->ip(),
            'content_type' => $contentType,
            'query' => $request->query(),
            'body' => $body,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhookExternalId(Request $request, array $payload): string
    {
        $header = trim((string) $request->header('Idempotency-Key', $request->header('X-Idempotency-Key', '')));
        if ($header !== '') {
            return mb_substr('wh-'.$header, 0, 190);
        }
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        foreach (['id', 'event_id', 'uuid', 'delivery_id'] as $key) {
            $value = trim((string) ($body[$key] ?? ''));
            if ($value !== '') {
                return mb_substr('wh-'.$value, 0, 190);
            }
        }

        return uniqid('wh-', true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhookFrom(Request $request, array $payload): string
    {
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        foreach (['from', 'email', 'sender', 'user_email'] as $key) {
            $value = trim((string) ($body[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return (string) ($payload['ip'] ?? $request->ip() ?? '');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhookSubject(array $payload): string
    {
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        foreach (['subject', 'event', 'type', 'title', 'name'] as $key) {
            $value = trim((string) ($body[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return 'Webhook';
    }

    private function truncate(string $value, int $max = 60000): string
    {
        if (strlen($value) <= $max) {
            return $value;
        }

        return substr($value, 0, $max)."\n…(truncated)";
    }

    private function lastAssistantText(?Conversation $conversation): ?string
    {
        if (! $conversation) {
            return null;
        }
        $message = $conversation->messages()
            ->where('role', 'assistant')
            ->orderByDesc('id')
            ->first();

        return $message?->content;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function messageId(array $row): string
    {
        $id = $row['id'] ?? $row['uid'] ?? '';
        $id = trim((string) $id);
        if ($id !== '') {
            return $id;
        }

        return sha1(json_encode([
            $row['from'] ?? '',
            $row['subject'] ?? '',
            $row['date'] ?? '',
            substr((string) ($row['snippet'] ?? $row['body'] ?? ''), 0, 80),
        ]));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function fromAddress(array $row): string
    {
        $from = $row['from'] ?? '';

        return is_string($from) ? $from : '';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function messageTime(array $row): int
    {
        $raw = $row['date'] ?? null;
        if (! $raw) {
            return 0;
        }
        try {
            return Carbon::parse($raw)->timestamp;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function receivedAt(array $row): ?Carbon
    {
        $raw = $row['date'] ?? null;
        if (! $raw) {
            return null;
        }
        try {
            return Carbon::parse($raw);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
