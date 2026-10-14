<?php

namespace App\Services\Executors;

use App\Models\Assistant;
use App\Models\Queue;
use App\Models\QueueItem;
use App\Services\EmailQueueProcessor;
use App\Services\MailPortalService;
use App\Services\QueueWebhookResponder;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Facades\Validator;
use Throwable;

class QueueBuilderExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function queue_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = Queue::query()->withCount('items')->orderByDesc('id');
        if ($this->isStaff()) {
            $query->with('user:id,name,email');
        } else {
            $query->where('user_id', $this->user->id);
        }
        $rows = $query->get()->map(fn (Queue $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function queue_get($arguments)
    {
        $queue = $this->findOwned($arguments['queue_id'] ?? null);
        if (! $queue) {
            return ['success' => false, 'error' => 'Queue not found'];
        }

        return ['success' => true, 'data' => $this->present($queue, true)];
    }

    public function queue_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'type' => 'nullable|in:'.Queue::TYPE_EMAIL.','.Queue::TYPE_WEBHOOK,
            'email' => 'nullable|email',
            'password' => 'nullable|string|min:8',
            'assistant_id' => 'nullable|integer',
            'prompt' => 'nullable|string',
            'callback_source' => 'nullable|in:'.implode(',', Queue::CALLBACK_SOURCES),
            'callback_url' => 'nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $type = ($arguments['type'] ?? Queue::TYPE_EMAIL) === Queue::TYPE_WEBHOOK
            ? Queue::TYPE_WEBHOOK
            : Queue::TYPE_EMAIL;
        if ($type === Queue::TYPE_EMAIL && (empty($arguments['email']) || empty($arguments['password']))) {
            return ['success' => false, 'error' => 'Email queues need a mailbox and password'];
        }
        try {
            $email = null;
            if ($type === Queue::TYPE_EMAIL) {
                $email = app(MailPortalService::class)->assertManagedEmail($arguments['email']);
            }
            $assistantId = $arguments['assistant_id'] ?? null;
            if ($assistantId) {
                $assistant = Assistant::query()->find($assistantId);
                if (! $assistant || ! CatalogAccess::mayUseAssistant($this->user, $assistant)) {
                    return ['success' => false, 'error' => 'Assistant not found'];
                }
            } else {
                $assistantId = CatalogAccess::usableAssistantsQuery($this->user)->orderBy('name')->value('id');
            }
            if (! $assistantId) {
                return ['success' => false, 'error' => 'Pick an assistant for the first step'];
            }
            $queue = Queue::create([
                'user_id' => $this->user->id,
                'name' => $arguments['name'],
                'type' => $type,
                'email' => $email,
                'password' => $type === Queue::TYPE_EMAIL ? $arguments['password'] : null,
                'webhook_token' => $type === Queue::TYPE_WEBHOOK ? Queue::newWebhookToken() : null,
                'callback_source' => $type === Queue::TYPE_WEBHOOK
                    ? $this->callbackSource($arguments['callback_source'] ?? null)
                    : Queue::CALLBACK_REQUEST,
                'callback_url' => $type === Queue::TYPE_WEBHOOK ? $this->normalizedCallbackUrl($arguments['callback_url'] ?? null) : null,
                'callback_token' => $type === Queue::TYPE_WEBHOOK ? Queue::newWebhookToken() : null,
                'steps' => [[
                    'handler' => 'assistant',
                    'assistant_id' => (int) $assistantId,
                    'prompt' => (string) ($arguments['prompt'] ?? ''),
                    'build_context' => true,
                ]],
                'is_active' => false,
            ]);

            return ['success' => true, 'data' => $this->present($queue->fresh(), true)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function queue_update($arguments)
    {
        $queue = $this->findOwned($arguments['queue_id'] ?? null);
        if (! $queue) {
            return ['success' => false, 'error' => 'Queue not found'];
        }
        $payload = [];
        foreach (['name'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if ($queue->isEmail()) {
            if (array_key_exists('email', $arguments) && $arguments['email'] !== '') {
                $payload['email'] = $arguments['email'];
            }
            if (! empty($payload['email'])) {
                try {
                    $payload['email'] = app(MailPortalService::class)->assertManagedEmail($payload['email']);
                } catch (Exception $e) {
                    return ['success' => false, 'error' => $e->getMessage()];
                }
            }
            if (! empty($arguments['password'])) {
                $payload['password'] = $arguments['password'];
            }
        }
        if ($queue->isWebhook()) {
            if (array_key_exists('callback_source', $arguments)) {
                $payload['callback_source'] = $this->callbackSource($arguments['callback_source']);
            }
            if (array_key_exists('callback_url', $arguments)) {
                $payload['callback_url'] = $this->normalizedCallbackUrl($arguments['callback_url']);
                if ($payload['callback_url'] && ! $queue->callback_token) {
                    $payload['callback_token'] = Queue::newWebhookToken();
                }
            }
        }
        if (array_key_exists('is_active', $arguments)) {
            $payload['is_active'] = (bool) $arguments['is_active'];
        }
        if (! empty($arguments['assistant_id']) || array_key_exists('prompt', $arguments)) {
            $steps = $queue->normalizedSteps();
            if (! $steps) {
                $steps = [[
                    'handler' => 'assistant',
                    'assistant_id' => null,
                    'prompt' => '',
                    'build_context' => true,
                ]];
            }
            if (! empty($arguments['assistant_id'])) {
                $assistant = Assistant::query()->find($arguments['assistant_id']);
                if (! $assistant || ! CatalogAccess::mayUseAssistant($this->user, $assistant)) {
                    return ['success' => false, 'error' => 'Assistant not found'];
                }
                $steps[0]['handler'] = 'assistant';
                $steps[0]['assistant_id'] = $assistant->id;
                $steps[0]['conversation_path_id'] = null;
            }
            if (array_key_exists('prompt', $arguments)) {
                $steps[0]['prompt'] = (string) $arguments['prompt'];
            }
            $payload['steps'] = $steps;
        }
        if ($payload) {
            $queue->update($payload);
        }

        return ['success' => true, 'data' => $this->present($queue->fresh(), true)];
    }

    public function queue_step($arguments)
    {
        $queue = $this->findOwned($arguments['queue_id'] ?? null);
        if (! $queue) {
            return ['success' => false, 'error' => 'Queue not found'];
        }
        try {
            $item = app(EmailQueueProcessor::class)->processNext($queue);

            return [
                'success' => true,
                'data' => [
                    'queue_id' => $queue->id,
                    'item' => $item ? [
                        'id' => $item->id,
                        'subject' => $item->subject,
                        'status' => $item->status,
                        'from_address' => $item->from_address,
                    ] : null,
                    'message' => $item
                        ? 'Processed one message.'
                        : ($queue->isWebhook() ? 'No pending webhooks.' : 'No new mail.'),
                ],
            ];
        } catch (Throwable $e) {
            $message = MailPortalService::redactSecrets($e->getMessage());
            $queue->last_error = $message;
            $queue->last_run_at = now();
            $queue->save();

            return ['success' => false, 'error' => $message];
        }
    }

    public function webhook_respond($arguments)
    {
        $state = is_array($this->conversation?->path_state) ? $this->conversation->path_state : [];
        $itemId = $state['queue_item_id'] ?? null;
        if (! $itemId) {
            return ['success' => false, 'error' => 'webhook_respond only works on a queue item conversation.'];
        }
        $item = QueueItem::query()->find($itemId);
        if (! $item) {
            return ['success' => false, 'error' => 'Queue item not found'];
        }
        $verdict = app(QueueWebhookResponder::class)->applyVerdict(
            $item,
            is_array($arguments) ? $arguments : []
        );

        return ['success' => true, 'data' => $verdict];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'queue_list',
                'description' => 'List queues (email and webhook). Admins see every user’s queues.',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'queue_get',
                'description' => 'Get one queue',
                'strict' => true,
                'parameters' => [
                    ['name' => 'queue_id', 'type' => 'integer', 'required' => true, 'description' => 'Queue id'],
                ],
            ],
            [
                'name' => 'queue_create',
                'description' => 'Create a paused queue with one assistant step. type=webhook generates a POST URL; type=richbot9000_email (default) watches a managed mailbox. After create, the app opens it. Leave it paused unless they ask to enable it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Queue name'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'richbot9000_email or webhook'],
                    ['name' => 'email', 'type' => 'string', 'required' => false, 'description' => 'Mailbox address on a managed domain (email queues)'],
                    ['name' => 'password', 'type' => 'string', 'required' => false, 'description' => 'Mailbox password (email queues)'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant for the first step'],
                    ['name' => 'prompt', 'type' => 'string', 'required' => false, 'description' => 'Prompt for the first step'],
                    ['name' => 'callback_source', 'type' => 'string', 'required' => false, 'description' => 'request, queue, or request_or_queue'],
                    ['name' => 'callback_url', 'type' => 'string', 'required' => false, 'description' => 'https callback URL stored on this webhook queue'],
                ],
            ],
            [
                'name' => 'queue_update',
                'description' => 'Update a queue this user owns. is_active turns polling (email) or webhook processing on or off.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'queue_id', 'type' => 'integer', 'required' => true, 'description' => 'Queue id'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Queue name'],
                    ['name' => 'email', 'type' => 'string', 'required' => false, 'description' => 'Mailbox address'],
                    ['name' => 'password', 'type' => 'string', 'required' => false, 'description' => 'New mailbox password'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant for the first step'],
                    ['name' => 'prompt', 'type' => 'string', 'required' => false, 'description' => 'Prompt for the first step'],
                    ['name' => 'is_active', 'type' => 'boolean', 'required' => false, 'description' => 'Enable or pause polling'],
                    ['name' => 'callback_source', 'type' => 'string', 'required' => false, 'description' => 'request, queue, or request_or_queue'],
                    ['name' => 'callback_url', 'type' => 'string', 'required' => false, 'description' => 'https callback URL stored on this webhook queue'],
                ],
            ],
            [
                'name' => 'queue_step',
                'description' => 'Process the next new email or pending webhook on this queue through its steps, even if the queue is paused.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'queue_id', 'type' => 'integer', 'required' => true, 'description' => 'Queue id'],
                ],
            ],
            [
                'name' => 'webhook_respond',
                'description' => 'Record a webhook queue verdict. Pass only allow, categories, severity, and reason. The system looks up the caller and delivers the result. Do not pass a URL.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'allow', 'type' => 'boolean', 'required' => true, 'description' => 'True if the content may be published'],
                    ['name' => 'categories', 'type' => 'array', 'required' => true, 'description' => 'Matched categories such as profanity, bullying, misinformation. Empty if clean.'],
                    ['name' => 'severity', 'type' => 'string', 'required' => true, 'description' => 'none, low, medium, or high'],
                    ['name' => 'reason', 'type' => 'string', 'required' => true, 'description' => 'Short explanation of the verdict'],
                ],
            ],
        ];
    }

    private function findOwned($id): ?Queue
    {
        if (! $id || ! $this->user) {
            return null;
        }

        $query = Queue::query()->withCount('items');
        if (! $this->isStaff()) {
            $query->where('user_id', $this->user->id);
        } else {
            $query->with('user:id,name,email');
        }

        return $query->find($id);
    }

    private function isStaff(): bool
    {
        return (bool) $this->user && ($this->user->isAdmin() || (int) $this->user->id === 1);
    }

    private function present(Queue $row, bool $detail = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'type' => $row->type,
            'type_label' => $row->type_label,
            'email' => $row->email,
            'webhook_url' => $row->webhook_url,
            'source_label' => $row->source_label,
            'callback_source' => $row->callbackSource(),
            'callback_source_label' => $row->callback_source_label,
            'callback_url' => $row->callback_url,
            'callback_token_set' => (bool) $row->callback_token_set,
            'is_active' => (bool) $row->is_active,
            'password_set' => (bool) $row->password_set,
            'items_count' => (int) ($row->items_count ?? $row->items()->count()),
            'last_run_at' => optional($row->last_run_at)?->toIso8601String(),
            'last_error' => $row->last_error,
            'steps' => $row->normalizedSteps(),
            'user_id' => $row->user_id,
            'user_name' => $row->user?->name,
        ];
        if ($detail) {
            $data['created_at'] = optional($row->created_at)->toIso8601String();
            if ($row->isWebhook()) {
                $data['callback_token'] = $this->maskSecret($row->getAttributes()['callback_token'] ?? null);
            }
        }

        return $data;
    }

    private function maskSecret($value): ?string
    {
        $value = (string) $value;
        if ($value === '') {
            return null;
        }

        return '…'.substr($value, -4);
    }

    private function callbackSource($value): string
    {
        $value = (string) $value;

        return in_array($value, Queue::CALLBACK_SOURCES, true) ? $value : Queue::CALLBACK_REQUEST;
    }

    private function normalizedCallbackUrl($value): ?string
    {
        $url = trim((string) $value);
        if ($url === '') {
            return null;
        }
        $unsafe = app(QueueWebhookResponder::class)->unsafeUrlReason($url, false);
        if ($unsafe) {
            throw new Exception($unsafe);
        }

        return $url;
    }
}
