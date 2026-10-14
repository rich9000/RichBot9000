<?php

namespace App\Http\Controllers;

use App\Models\Assistant;
use App\Models\ConversationPath;
use App\Models\Queue;
use App\Services\EmailQueueProcessor;
use App\Services\MailPortalService;
use App\Services\QueueWebhookResponder;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class QueueController extends Controller
{
    public function __construct(
        private MailPortalService $mail,
        private EmailQueueProcessor $processor,
        private QueueWebhookResponder $responder,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Queue::query()->withCount('items')->orderByDesc('id');
        if (! $user->isAdmin() && (int) $user->id !== 1) {
            $query->where('user_id', $user->id);
        } else {
            $query->with('user:id,name,email');
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Queue::class);
        $validated = $this->validated($request, true);
        $type = $validated['type'] ?? Queue::TYPE_EMAIL;
        $queue = Queue::create([
            'user_id' => $request->user()->id,
            'name' => $validated['name'],
            'type' => $type,
            'email' => $type === Queue::TYPE_EMAIL ? ($validated['email'] ?? null) : null,
            'password' => $type === Queue::TYPE_EMAIL ? ($validated['password'] ?? null) : null,
            'webhook_token' => $type === Queue::TYPE_WEBHOOK ? Queue::newWebhookToken() : null,
            'callback_source' => $type === Queue::TYPE_WEBHOOK
                ? ($validated['callback_source'] ?? Queue::CALLBACK_REQUEST)
                : Queue::CALLBACK_REQUEST,
            'callback_url' => $type === Queue::TYPE_WEBHOOK ? ($validated['callback_url'] ?? null) : null,
            'callback_token' => $type === Queue::TYPE_WEBHOOK ? Queue::newWebhookToken() : null,
            'steps' => $validated['steps'],
            'is_active' => false,
        ]);

        return response()->json($this->present($queue->fresh()), 201);
    }

    public function show(Request $request, Queue $queue): JsonResponse
    {
        $this->authorize('view', $queue);
        $queue->loadCount('items');
        $items = $queue->items()->limit(80)->get();
        $payload = $this->present($queue);
        $payload['items'] = $items;

        return response()->json($payload);
    }

    public function update(Request $request, Queue $queue): JsonResponse
    {
        $this->authorize('update', $queue);
        $validated = $this->validated($request, false);
        $payload = [];
        foreach (['name', 'steps', 'is_active'] as $field) {
            if (array_key_exists($field, $validated)) {
                $payload[$field] = $validated[$field];
            }
        }
        if ($queue->isWebhook()) {
            foreach (['callback_source', 'callback_url'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $payload[$field] = $validated[$field];
                }
            }
            if (array_key_exists('callback_url', $payload) && ! $queue->callback_token) {
                $payload['callback_token'] = Queue::newWebhookToken();
            }
        }
        if ($queue->isEmail()) {
            if (array_key_exists('email', $validated)) {
                $payload['email'] = $validated['email'];
            }
            if (! empty($validated['password'])) {
                $payload['password'] = $validated['password'];
            }
        }
        if ($payload) {
            $queue->update($payload);
        }

        return response()->json($this->present($queue->fresh()->loadCount('items')));
    }

    public function destroy(Request $request, Queue $queue): JsonResponse
    {
        $this->authorize('delete', $queue);
        $queue->delete();

        return response()->json(['message' => 'Queue deleted.']);
    }

    public function step(Request $request, Queue $queue): JsonResponse
    {
        $this->authorize('update', $queue);
        try {
            $item = $this->processor->processNext($queue);
            $empty = $queue->isWebhook() ? 'No pending webhooks.' : 'No new mail.';

            return response()->json([
                'message' => $item ? 'Processed one message.' : $empty,
                'item' => $item,
                'queue' => $this->present($queue->fresh()->loadCount('items')),
            ]);
        } catch (Throwable $e) {
            $message = $this->safeError($e->getMessage());
            $queue->last_error = $message;
            $queue->last_run_at = now();
            $queue->save();

            return response()->json([
                'message' => $message,
            ], 422);
        }
    }

    private function safeError(string $message): string
    {
        return MailPortalService::redactSecrets($message);
    }

    public function rotateWebhook(Request $request, Queue $queue): JsonResponse
    {
        $this->authorize('update', $queue);
        if (! $queue->isWebhook()) {
            throw ValidationException::withMessages(['type' => 'Only webhook queues have a POST URL.']);
        }
        $queue->webhook_token = Queue::newWebhookToken();
        $queue->save();

        return response()->json($this->present($queue->fresh()->loadCount('items')));
    }

    public function rotateCallbackToken(Request $request, Queue $queue): JsonResponse
    {
        $this->authorize('update', $queue);
        if (! $queue->isWebhook()) {
            throw ValidationException::withMessages(['type' => 'Only webhook queues have a callback token.']);
        }
        $queue->callback_token = Queue::newWebhookToken();
        $queue->save();

        return response()->json($this->present($queue->fresh()->loadCount('items')));
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $type = $creating
            ? (($request->input('type') === Queue::TYPE_WEBHOOK) ? Queue::TYPE_WEBHOOK : Queue::TYPE_EMAIL)
            : null;
        $emailRequired = $creating && $type === Queue::TYPE_EMAIL;
        foreach (['playbook_id', 'playbook_assistant_id'] as $key) {
            if ($request->input($key) === '') {
                $request->merge([$key => null]);
            }
        }
        $rules = [
            'name' => ($creating ? 'required' : 'sometimes').'|string|max:255',
            'type' => $creating
                ? ['nullable', Rule::in([Queue::TYPE_EMAIL, Queue::TYPE_WEBHOOK])]
                : 'prohibited',
            'email' => ($emailRequired ? 'required' : 'sometimes').'|nullable|email',
            'password' => ($emailRequired ? 'required' : 'nullable').'|string|min:8|max:128',
            'is_active' => 'sometimes|boolean',
            'steps' => ($creating ? 'required' : 'sometimes').'|array|min:1',
            'steps.*.handler' => 'required_with:steps|in:assistant,conversation_path',
            'steps.*.assistant_id' => 'nullable|integer',
            'steps.*.conversation_path_id' => 'nullable|integer',
            'steps.*.prompt' => 'nullable|string',
            'steps.*.build_context' => 'nullable|boolean',
            'playbook_id' => 'sometimes|nullable|integer|exists:ai_playbooks,id',
            'playbook_assistant_id' => 'sometimes|nullable|integer|exists:assistants,id',
            'callback_source' => ['sometimes', 'nullable', Rule::in(Queue::CALLBACK_SOURCES)],
            'callback_url' => 'sometimes|nullable|string|max:2000',
        ];
        $validated = $request->validate($rules);
        if ($creating) {
            $validated['type'] = $type;
        }
        $webhook = $creating ? $type === Queue::TYPE_WEBHOOK : $request->route('queue')?->isWebhook();
        if ($webhook && array_key_exists('callback_url', $validated)) {
            $validated['callback_url'] = trim((string) $validated['callback_url']);
            $validated['callback_url'] = $validated['callback_url'] !== '' ? $validated['callback_url'] : null;
            if ($validated['callback_url']) {
                $unsafe = $this->responder->unsafeUrlReason($validated['callback_url'], false);
                if ($unsafe) {
                    throw ValidationException::withMessages(['callback_url' => $unsafe]);
                }
            }
        }
        if ($webhook) {
            $source = $validated['callback_source'] ?? ($creating ? Queue::CALLBACK_REQUEST : $request->route('queue')?->callbackSource());
            $url = $validated['callback_url'] ?? ($creating ? null : $request->route('queue')?->callback_url);
            if ($source === Queue::CALLBACK_QUEUE && ! trim((string) $url)) {
                throw ValidationException::withMessages([
                    'callback_url' => 'This queue needs a callback URL when the source is This queue.',
                ]);
            }
        }
        if (! $webhook) {
            unset($validated['callback_source'], $validated['callback_url']);
        }
        if (! empty($validated['email'])) {
            try {
                $validated['email'] = $this->mail->assertManagedEmail($validated['email']);
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages(['email' => $e->getMessage()]);
            }
        }
        if (isset($validated['steps'])) {
            $validated['steps'] = $this->normalizeSteps($request->user(), $validated['steps']);
        }
        if (! empty($validated['playbook_id']) && empty($validated['playbook_assistant_id'])) {
            throw ValidationException::withMessages([
                'playbook_assistant_id' => 'Pick an assistant to run this playbook.',
            ]);
        }
        if (! empty($validated['playbook_assistant_id'])) {
            $assistant = Assistant::query()->find($validated['playbook_assistant_id']);
            if (! $assistant || ! CatalogAccess::mayUseAssistant($request->user(), $assistant)) {
                throw ValidationException::withMessages([
                    'playbook_assistant_id' => 'Pick an assistant this account can use.',
                ]);
            }
        }

        return $validated;
    }

    /**
     * @param  array<int, mixed>  $steps
     * @return array<int, array<string, mixed>>
     */
    private function normalizeSteps($user, array $steps): array
    {
        $out = [];
        foreach (array_values($steps) as $index => $step) {
            if (! is_array($step)) {
                continue;
            }
            $handler = ($step['handler'] ?? 'assistant') === 'conversation_path'
                ? 'conversation_path'
                : 'assistant';
            $row = [
                'handler' => $handler,
                'prompt' => (string) ($step['prompt'] ?? ''),
                'build_context' => array_key_exists('build_context', $step)
                    ? (bool) $step['build_context']
                    : true,
            ];
            if ($handler === 'assistant') {
                $assistantId = (int) ($step['assistant_id'] ?? 0);
                $assistant = $assistantId ? Assistant::query()->find($assistantId) : null;
                if (! $assistant || ! CatalogAccess::mayUseAssistant($user, $assistant)) {
                    throw ValidationException::withMessages([
                        "steps.$index.assistant_id" => 'Pick an assistant this account can use.',
                    ]);
                }
                $row['assistant_id'] = $assistant->id;
                $row['conversation_path_id'] = null;
            } else {
                $pathId = (int) ($step['conversation_path_id'] ?? 0);
                $path = $pathId ? ConversationPath::query()->find($pathId) : null;
                if (! $path) {
                    throw ValidationException::withMessages([
                        "steps.$index.conversation_path_id" => 'Pick a conversation path.',
                    ]);
                }
                $row['conversation_path_id'] = $path->id;
                $row['assistant_id'] = null;
            }
            $out[] = $row;
        }
        if (! $out) {
            throw ValidationException::withMessages(['steps' => 'Add at least one step.']);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Queue $queue): array
    {
        $queue->loadMissing(['playbook:id,name,slug', 'playbookAssistant:id,name']);
        $queue->makeVisible(['callback_token']);

        return $queue->toArray();
    }
}
