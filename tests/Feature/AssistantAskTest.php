<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Tool;
use App\Models\User;
use App\Services\AssistantAskService;
use App\Services\AssistantChatService;
use App\Services\Executors\AssistantChatExecutor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantAskTest extends TestCase
{
    use DatabaseTransactions;

    /** @var array<int, array{assistant: int, said: string}> */
    private array $turns = [];

    protected function setUp(): void
    {
        parent::setUp();
        // No real model calls: each turn echoes the last user message and saves it like runTurn does.
        $this->mock(AssistantChatService::class, function ($mock) {
            $mock->shouldReceive('runTurn')->andReturnUsing(function (Conversation $conversation, Assistant $assistant) {
                $said = (string) $conversation->messages()->where('role', 'user')->orderByDesc('created_at')->orderByDesc('id')->value('content');
                $this->turns[] = ['assistant' => $assistant->id, 'said' => $said];
                $reply = $assistant->name.' heard: '.$said;
                $conversation->addMessage('assistant', $reply);

                return $reply;
            });
        });
    }

    public function test_ask_starts_and_continues_a_conversation(): void
    {
        [$user, $morgan] = $this->fixture();

        $first = $this->actingAs($user, 'sanctum')
            ->postJson('/api/assistants/'.$morgan->id.'/ask', ['message' => 'hello'])
            ->assertOk()
            ->assertJson(['success' => true, 'assistant_id' => $morgan->id, 'reply' => 'Morgan heard: hello']);
        $conversationId = $first->json('conversation_id');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/assistants/'.$morgan->id.'/ask', ['message' => 'again', 'conversation_id' => $conversationId])
            ->assertOk()
            ->assertJson(['conversation_id' => $conversationId, 'reply' => 'Morgan heard: again']);

        $conversation = Conversation::find($conversationId);
        $this->assertSame($user->id, (int) $conversation->user_id);
        $this->assertSame(
            ['system', 'user', 'assistant', 'user', 'assistant'],
            $conversation->messages()->orderBy('created_at')->orderBy('id')->pluck('role')->all()
        );
    }

    public function test_ask_refuses_other_peoples_assistants_and_conversations(): void
    {
        [$user, $morgan, $other] = $this->fixture();
        $stranger = User::factory()->create(['email' => 'ask-'.uniqid('', true).'@example.com']);
        $private = Assistant::query()->create(['user_id' => $stranger->id, 'name' => 'Private', 'system_message' => 'x', 'is_public' => false]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/assistants/'.$private->id.'/ask', ['message' => 'hi'])
            ->assertStatus(403);

        $conversationId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/assistants/'.$morgan->id.'/ask', ['message' => 'hi'])
            ->json('conversation_id');

        // Wrong assistant for that conversation.
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/assistants/'.$other->id.'/ask', ['message' => 'hi', 'conversation_id' => $conversationId])
            ->assertStatus(422);

        // Someone else's conversation looks missing.
        $strangerOwn = Assistant::query()->create(['user_id' => $stranger->id, 'name' => 'Mine', 'system_message' => 'x']);
        $theirs = Conversation::query()->create(['id' => (string) Str::uuid(), 'title' => 'x', 'user_id' => $stranger->id, 'assistant_id' => $strangerOwn->id]);
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/assistants/'.$strangerOwn->id.'/ask', ['message' => 'hi', 'conversation_id' => $theirs->id])
            ->assertStatus(403);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/assistants/'.$morgan->id.'/ask', [])
            ->assertStatus(422);

        $this->assertCount(1, $this->turns);
    }

    public function test_mcp_chat_with_assistant_defaults_to_the_tokens_assistant(): void
    {
        [$user, $morgan, $other] = $this->fixture();
        $tool = $this->tool();
        $morgan->tools()->attach($tool->id);
        $token = $user->createToken('ask-test', ['mcp:assistant:'.$morgan->id])->plainTextToken;

        $names = collect($this->mcp($token, 'tools/list')->json('result.tools'))->pluck('name')->all();
        $this->assertContains('chat_with_assistant', $names);

        $text = $this->mcp($token, 'tools/call', ['name' => 'chat_with_assistant', 'arguments' => ['message' => 'status?']])
            ->assertOk()
            ->json('result.content.0.text');
        $result = json_decode($text, true);
        $this->assertTrue($result['success']);
        $this->assertSame('Morgan heard: status?', $result['data']['reply']);

        // Naming another assistant talks to that one instead; the conversation can continue.
        $text = $this->mcp($token, 'tools/call', ['name' => 'chat_with_assistant', 'arguments' => ['message' => 'one', 'assistant' => 'other']])
            ->json('result.content.0.text');
        $data = json_decode($text, true)['data'];
        $this->assertSame($other->id, $data['assistant_id']);
        $text = $this->mcp($token, 'tools/call', ['name' => 'chat_with_assistant', 'arguments' => ['message' => 'two', 'assistant' => (string) $other->id, 'conversation_id' => $data['conversation_id']]])
            ->json('result.content.0.text');
        $this->assertSame($data['conversation_id'], json_decode($text, true)['data']['conversation_id']);
    }

    public function test_assistant_cannot_chat_with_itself_or_nest_forever(): void
    {
        [$user, $morgan, $other] = $this->fixture();
        $conversation = Conversation::query()->create(['id' => (string) Str::uuid(), 'title' => 'x', 'user_id' => $user->id, 'assistant_id' => $morgan->id]);
        $executor = new AssistantChatExecutor($user);
        $executor->setAssistant($morgan);
        $executor->setConversation($conversation);

        $this->assertFalse($executor->chat_with_assistant(['message' => 'hi'])['success']);
        $this->assertStringContainsString('itself', $executor->chat_with_assistant(['message' => 'hi', 'assistant' => 'Morgan'])['error']);
        $this->assertStringContainsString('No assistant', $executor->chat_with_assistant(['message' => 'hi', 'assistant' => 'Nobody'])['error']);
        $this->assertTrue($executor->chat_with_assistant(['message' => 'hi', 'assistant' => 'Other'])['success']);

        $depth = new \ReflectionProperty(AssistantAskService::class, 'depth');
        $depth->setValue(null, AssistantAskService::MAX_DEPTH);
        try {
            $this->assertStringContainsString('deep', $executor->chat_with_assistant(['message' => 'hi', 'assistant' => 'Other'])['error']);
        } finally {
            $depth->setValue(null, 0);
        }
    }

    private function mcp(string $token, string $method, array $params = [])
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params ?: new \stdClass(),
        ], ['Authorization' => 'Bearer '.$token]);
    }

    private function tool(): Tool
    {
        $existing = Tool::query()->where('executor_method', 'chat_with_assistant')->first();
        if ($existing) {
            return $existing;
        }
        (require database_path('migrations/2026_10_26_120000_add_chat_with_assistant_tool.php'))->up();

        return Tool::query()->where('executor_method', 'chat_with_assistant')->firstOrFail();
    }

    private function fixture(): array
    {
        $user = User::factory()->create(['email' => 'ask-'.uniqid('', true).'@example.com']);
        $a = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Morgan', 'system_message' => 'x']);
        $b = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Other', 'system_message' => 'x']);

        return [$user, $a, $b];
    }
}
