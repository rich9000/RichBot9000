<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Queue;
use App\Models\QueueItem;
use App\Models\User;
use App\Services\ConversationPathTextRunner;
use App\Services\Executors\QueueBuilderExecutor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookQueueTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        return User::factory()->create([
            'email' => 'queue-wh-'.uniqid('', true).'@example.com',
        ]);
    }

    private function assistant(User $user): Assistant
    {
        return Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Queue webhook assistant',
            'system_message' => 'Turn inbound payloads into a short summary.',
        ]);
    }

    private function createWebhook(User $user, Assistant $assistant, array $extra = [])
    {
        return $this->actingAs($user, 'sanctum')
            ->postJson('/api/queues', array_merge([
                'name' => 'Inbound hooks',
                'type' => Queue::TYPE_WEBHOOK,
                'steps' => [[
                    'handler' => 'assistant',
                    'assistant_id' => $assistant->id,
                    'prompt' => 'Summarize this webhook.',
                    'build_context' => true,
                ]],
            ], $extra));
    }

    public function test_unknown_webhook_token_is_not_found(): void
    {
        $this->getJson('/api/queues/hooks/not-a-real-token')->assertStatus(404);
        $this->postJson('/api/queues/hooks/not-a-real-token', ['hello' => 'world'])->assertStatus(404);
    }

    public function test_creating_a_webhook_queue_returns_a_post_url(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);

        $this->createWebhook($user, $assistant)
            ->assertCreated()
            ->assertJsonPath('type', Queue::TYPE_WEBHOOK)
            ->assertJsonPath('type_label', 'Webhook')
            ->assertJsonPath('source_label', 'Webhook')
            ->assertJsonMissingPath('webhook_token');

        $queue = Queue::query()->where('user_id', $user->id)->latest('id')->first();
        $this->assertNotNull($queue);
        $this->assertTrue($queue->isWebhook());
        $this->assertNotEmpty($queue->webhook_url);
        $this->assertStringContainsString('/api/queues/hooks/', $queue->webhook_url);
        $this->assertFalse($queue->is_active);
    }

    public function test_paused_webhook_stores_post_body_as_pending(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $this->postJson('/api/queues/hooks/'.$token, [
            'event' => 'order.created',
            'email' => 'buyer@example.com',
            'id' => 'evt_123',
            'note' => 'Ship it',
        ])
            ->assertStatus(202)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('queued', true);

        $item = QueueItem::query()->where('queue_id', $queue->id)->first();
        $this->assertNotNull($item);
        $this->assertSame('pending', $item->status);
        $this->assertSame('buyer@example.com', $item->from_address);
        $this->assertSame('order.created', $item->subject);
        $this->assertSame('evt_123', str_replace('wh-', '', $item->external_id));
        $this->assertSame('Ship it', $item->payload['body']['note'] ?? null);
    }

    public function test_active_webhook_posts_run_through_the_assistant(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mock(ConversationPathTextRunner::class, function ($mock) {
            $mock->shouldReceive('runAssistantOnce')
                ->once()
                ->andReturnUsing(function ($owner, $asst, $prompt, $options = []) {
                    $this->assertStringContainsString('order.paid', $prompt);
                    $this->assertStringContainsString('sku-9', $prompt);
                    $conversation = Conversation::create([
                        'title' => $options['title'] ?? 'webhook',
                        'user_id' => $owner?->id,
                        'type' => $options['type'] ?? 'webhook_queue',
                        'status' => 'active',
                        'assistant_id' => $asst->id,
                    ]);
                    $conversation->addMessage('user', $prompt);
                    $conversation->addMessage('assistant', 'Paid order noted.');

                    return $conversation->fresh();
                });
        });

        $created = $this->createWebhook($user, $assistant)->json();
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/queues/'.$created['id'], ['is_active' => true])
            ->assertOk();

        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $this->postJson('/api/queues/hooks/'.$token, [
            'event' => 'order.paid',
            'sku' => 'sku-9',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $item = QueueItem::query()->where('queue_id', $queue->id)->first();
        $this->assertSame('processed', $item->status);
        $this->assertSame('Paid order noted.', $item->result_text);
        $this->assertNotEmpty($item->conversation_id);
    }

    public function test_idempotency_key_does_not_create_a_second_item(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $first = $this->postJson('/api/queues/hooks/'.$token, ['hello' => 'one'], [
            'Idempotency-Key' => 'delivery-77',
        ])->assertStatus(202)->json();

        $second = $this->postJson('/api/queues/hooks/'.$token, ['hello' => 'two'], [
            'Idempotency-Key' => 'delivery-77',
        ])->assertStatus(202)->json();

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, QueueItem::query()->where('queue_id', $queue->id)->count());
    }

    public function test_rotating_the_webhook_url_invalidates_the_old_token(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $old = $queue->getAttributes()['webhook_token'];

        $rotated = $this->actingAs($user, 'sanctum')
            ->postJson('/api/queues/'.$queue->id.'/webhook-token')
            ->assertOk()
            ->json();

        $this->assertNotSame($created['webhook_url'], $rotated['webhook_url']);
        $this->postJson('/api/queues/hooks/'.$old, ['x' => 1])->assertStatus(404);

        $queue->refresh();
        $this->postJson('/api/queues/hooks/'.$queue->getAttributes()['webhook_token'], ['x' => 1])
            ->assertStatus(202);
    }

    public function test_step_processes_a_pending_webhook(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mock(ConversationPathTextRunner::class, function ($mock) {
            $mock->shouldReceive('runAssistantOnce')
                ->once()
                ->andReturnUsing(function ($owner, $asst, $prompt, $options = []) {
                    $conversation = Conversation::create([
                        'title' => $options['title'] ?? 'webhook',
                        'user_id' => $owner?->id,
                        'type' => $options['type'] ?? 'webhook_queue',
                        'status' => 'active',
                        'assistant_id' => $asst->id,
                    ]);
                    $conversation->addMessage('user', $prompt);
                    $conversation->addMessage('assistant', 'Stepped.');

                    return $conversation->fresh();
                });
        });

        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];
        $this->postJson('/api/queues/hooks/'.$token, ['title' => 'Manual step'])->assertStatus(202);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/queues/'.$queue->id.'/step')
            ->assertOk()
            ->assertJsonPath('item.status', 'processed')
            ->assertJsonPath('item.result_text', 'Stepped.');
    }

    public function test_sync_wait_returns_parsed_result(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mockAssistantJson($this->verdictJson());

        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $this->postJson('/api/queues/hooks/'.$token.'?wait=1', [
            'id' => 'comment-991',
            'text' => 'You are worthless',
        ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('queued', false)
            ->assertJsonPath('external_id', 'comment-991')
            ->assertJsonPath('result.allow', false)
            ->assertJsonPath('result.categories.0', 'bullying')
            ->assertJsonPath('result.severity', 'medium')
            ->assertJsonPath('result.reason', 'Insult directed at a person');

        $item = QueueItem::query()->where('queue_id', $queue->id)->first();
        $this->assertSame(false, $item->verdict['allow']);
    }

    public function test_poll_get_pending_then_processed(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mockAssistantJson($this->verdictJson());

        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $posted = $this->postJson('/api/queues/hooks/'.$token, [
            'id' => 'comment-991',
            'text' => 'hello',
        ])
            ->assertStatus(202)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('queued', true)
            ->assertJsonPath('result', null)
            ->json();

        $this->getJson('/api/queues/hooks/'.$token.'/items/'.$posted['id'])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('result', null);

        $this->getJson('/api/queues/hooks/'.$token.'/items/comment-991')
            ->assertOk()
            ->assertJsonPath('id', $posted['id'])
            ->assertJsonPath('external_id', 'comment-991');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/queues/'.$queue->id.'/step')
            ->assertOk();

        $this->getJson('/api/queues/hooks/'.$token.'/items/wh-comment-991')
            ->assertOk()
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('queued', false)
            ->assertJsonPath('result.allow', false)
            ->assertJsonMissingPath('result_text');
    }

    public function test_callback_posts_the_result_envelope(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response(['received' => true], 200),
        ]);

        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mockAssistantJson($this->verdictJson());

        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $this->postJson('/api/queues/hooks/'.$token, [
            'id' => 'comment-2',
            'text' => 'mean comment',
            'callback_url' => 'https://example.com/hooks/moderation',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('result.allow', false);

        $item = QueueItem::query()->where('queue_id', $queue->id)->first();
        $this->assertSame('sent', $item->callback_status);

        Http::assertSent(function ($request) use ($item) {
            return $request->url() === 'https://example.com/hooks/moderation'
                && $request['ok'] === true
                && $request['id'] === $item->id
                && $request['result']['allow'] === false
                && $request['result']['severity'] === 'medium';
        });
    }

    public function test_ssrf_callback_url_is_rejected(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $this->postJson('/api/queues/hooks/'.$token, [
            'text' => 'hello',
            'callback_url' => 'https://127.0.0.1/steal',
        ])->assertStatus(422)->assertJsonPath('ok', false);

        $this->postJson('/api/queues/hooks/'.$token, [
            'text' => 'hello',
            'callback_url' => 'https://localhost/steal',
        ])->assertStatus(422);

        $this->postJson('/api/queues/hooks/'.$token, [
            'text' => 'hello',
            'callback_url' => 'http://example.com/hooks',
        ])->assertStatus(422);

        $this->assertSame(0, QueueItem::query()->where('queue_id', $queue->id)->count());
    }

    public function test_webhook_respond_without_queue_item_fails(): void
    {
        $user = $this->user();
        $conversation = Conversation::create([
            'title' => 'plain chat',
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
        ]);
        $executor = new QueueBuilderExecutor($user);
        $executor->setConversation($conversation);
        $result = $executor->webhook_respond([
            'allow' => true,
            'categories' => [],
            'severity' => 'none',
            'reason' => 'Clean',
        ]);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('queue item', strtolower($result['error'] ?? ''));
    }

    public function test_duplicate_id_does_not_reprocess(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mockAssistantJson($this->verdictJson(), 1);

        $created = $this->createWebhook($user, $assistant)->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $first = $this->postJson('/api/queues/hooks/'.$token.'?wait=1', [
            'id' => 'dup-1',
            'text' => 'one',
        ])->assertOk()->json();

        $second = $this->postJson('/api/queues/hooks/'.$token.'?wait=1', [
            'id' => 'dup-1',
            'text' => 'two',
        ])->assertOk()->json();

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, QueueItem::query()->where('queue_id', $queue->id)->count());
        $this->assertSame('processed', $second['status']);
        $this->assertSame(false, $second['result']['allow']);
    }

    public function test_queue_callback_url_and_token_are_used(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response(['received' => true], 200),
        ]);

        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mockAssistantJson($this->verdictJson());

        $created = $this->createWebhook($user, $assistant)->json();
        $this->assertNotEmpty($created['callback_token']);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/queues/'.$created['id'], [
                'callback_source' => Queue::CALLBACK_QUEUE,
                'callback_url' => 'https://example.com/hooks/moderation',
            ])
            ->assertOk()
            ->assertJsonPath('callback_source', Queue::CALLBACK_QUEUE)
            ->assertJsonPath('callback_url', 'https://example.com/hooks/moderation');

        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];
        $callbackToken = $queue->getAttributes()['callback_token'];

        $this->postJson('/api/queues/hooks/'.$token, [
            'id' => 'from-queue',
            'text' => 'mean comment',
            'callback_url' => 'https://evil.example/steal',
        ])
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        Http::assertSent(function ($request) use ($callbackToken) {
            return $request->url() === 'https://example.com/hooks/moderation'
                && $request->hasHeader('Authorization', 'Bearer '.$callbackToken)
                && $request['result']['allow'] === false;
        });
        Http::assertNotSent(fn ($request) => $request->url() === 'https://evil.example/steal');
    }

    public function test_request_or_queue_falls_back_to_stored_url(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response(['received' => true], 200),
        ]);

        $user = $this->user();
        $assistant = $this->assistant($user);
        $this->mockAssistantJson($this->verdictJson());

        $created = $this->createWebhook($user, $assistant, [
            'callback_source' => Queue::CALLBACK_REQUEST_OR_QUEUE,
            'callback_url' => 'https://example.com/hooks/fallback',
        ])->json();
        $queue = Queue::query()->find($created['id']);
        $token = $queue->getAttributes()['webhook_token'];

        $this->postJson('/api/queues/hooks/'.$token, [
            'id' => 'fallback-1',
            'text' => 'hello',
        ])->assertOk();

        Http::assertSent(fn ($request) => $request->url() === 'https://example.com/hooks/fallback');
    }

    public function test_stored_callback_url_rejects_ssrf(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $created = $this->createWebhook($user, $assistant)->json();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/queues/'.$created['id'], [
                'callback_source' => Queue::CALLBACK_QUEUE,
                'callback_url' => 'https://127.0.0.1/steal',
            ])
            ->assertStatus(422);
    }

    private function verdictJson(): string
    {
        return json_encode([
            'allow' => false,
            'categories' => ['bullying'],
            'severity' => 'medium',
            'reason' => 'Insult directed at a person',
        ], JSON_UNESCAPED_SLASHES);
    }

    private function mockAssistantJson(string $text, int $times = 1): void
    {
        $this->mock(ConversationPathTextRunner::class, function ($mock) use ($text, $times) {
            $mock->shouldReceive('runAssistantOnce')
                ->times($times)
                ->andReturnUsing(function ($owner, $asst, $prompt, $options = []) use ($text) {
                    $conversation = Conversation::create([
                        'title' => $options['title'] ?? 'webhook',
                        'user_id' => $owner?->id,
                        'type' => $options['type'] ?? 'webhook_queue',
                        'status' => 'active',
                        'assistant_id' => $asst->id,
                        'path_state' => $options['path_state'] ?? null,
                    ]);
                    $conversation->addMessage('user', $prompt);
                    $conversation->addMessage('assistant', $text);

                    return $conversation->fresh();
                });
        });
    }
}
