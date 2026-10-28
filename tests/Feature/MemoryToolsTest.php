<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Tool;
use App\Models\User;
use App\Services\Executors\MemoryExecutor;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class MemoryToolsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_save_and_recall_across_conversations_with_scopes(): void
    {
        [$user, $morgan, $other] = $this->fixture();
        $first = $this->memory($user, $morgan, $this->conversation($user));
        $first->memory_save(['name' => 'customer.ethan.phone', 'value' => '816-555-0142']);
        $first->memory_save(['name' => 'customer.ethan.phone', 'value' => 'private note', 'scope' => 'assistant']);
        $first->memory_save(['name' => 'customer.ana.phone', 'value' => '913-555-0100']);

        // A new conversation still sees them. Morgan's own memory wins over the account one.
        $later = $this->memory($user, $morgan, $this->conversation($user));
        $this->assertSame('private note', $later->memory_get(['name' => 'customer.ethan.phone'])['data']['value']);
        $this->assertSame('816-555-0142', $later->memory_get(['name' => 'customer.ethan.phone', 'scope' => 'account'])['data']['value']);

        // Another assistant on the account sees only the account memory.
        $theirs = $this->memory($user, $other, null);
        $this->assertSame('816-555-0142', $theirs->memory_get(['name' => 'customer.ethan.phone'])['data']['value']);
        $this->assertSame(2, $theirs->memory_list([])['data']['total']);

        // Saving again updates instead of duplicating.
        $later->memory_save(['name' => 'customer.ana.phone', 'value' => '913-555-0199']);
        $this->assertSame('913-555-0199', $theirs->memory_get(['name' => 'customer.ana.phone'])['data']['value']);
        $this->assertSame(3, $later->memory_list([])['data']['total']);
    }

    public function test_list_is_paginated_newest_first(): void
    {
        [$user, $morgan] = $this->fixture();
        $memory = $this->memory($user, $morgan, null);
        foreach (range(1, 5) as $i) {
            $memory->memory_save(['name' => 'note.'.$i, 'value' => 'v'.$i]);
            \App\Models\Memory::query()->where('name', 'note.'.$i)->update(['updated_at' => now()->addSeconds($i)]);
        }

        $page1 = $memory->memory_list(['per_page' => 2])['data'];
        $page3 = $memory->memory_list(['per_page' => 2, 'page' => 3])['data'];
        $this->assertSame(['note.5', 'note.4'], array_column($page1['items'], 'name'));
        $this->assertTrue($page1['has_more']);
        $this->assertSame(['note.1'], array_column($page3['items'], 'name'));
        $this->assertFalse($page3['has_more']);
        $this->assertSame(5, $page1['total']);
        $this->assertSame(50, $memory->memory_list(['per_page' => 500])['data']['per_page']);
    }

    public function test_wildcard_search_over_name_and_value(): void
    {
        [$user, $morgan] = $this->fixture();
        $memory = $this->memory($user, $morgan, null);
        $memory->memory_save(['name' => 'customer.ethan.phone', 'value' => '816-555-0142']);
        $memory->memory_save(['name' => 'customer.ethan.email', 'value' => 'ethan@example.com']);
        $memory->memory_save(['name' => 'project.eyelayer.status', 'value' => 'Waiting on Ethan']);
        $memory->memory_save(['name' => 'discount', 'value' => '100% off']);

        $names = fn (array $args) => array_column($memory->memory_search($args)['data']['items'], 'name');
        $this->assertEqualsCanonicalizing(['customer.ethan.phone'], $names(['query' => 'customer.*.phone']));
        $this->assertEqualsCanonicalizing(['customer.ethan.phone', 'customer.ethan.email'], $names(['query' => 'customer.ethan.*', 'in' => 'name']));
        $this->assertEqualsCanonicalizing(['customer.ethan.phone', 'customer.ethan.email', 'project.eyelayer.status'], $names(['query' => 'ethan']));
        $this->assertEqualsCanonicalizing(['customer.ethan.email', 'project.eyelayer.status'], $names(['query' => 'ethan', 'in' => 'value']));
        $this->assertEqualsCanonicalizing(['discount'], $names(['query' => '100%']));
        $this->assertSame([], $names(['query' => '1_0']));
    }

    public function test_accounts_are_isolated_and_delete_waits_for_approval(): void
    {
        [$user, $morgan] = $this->fixture();
        [$stranger, $theirs] = $this->fixture();
        $this->memory($user, $morgan, null)->memory_save(['name' => 'secret.code', 'value' => '1234']);

        $this->assertFalse($this->memory($stranger, $theirs, null)->memory_get(['name' => 'secret.code'])['success']);
        $this->assertSame(0, $this->memory($stranger, $theirs, null)->memory_search(['query' => '*'])['data']['total']);

        $tool = Tool::query()->where('name', 'memory_delete')->firstOrFail();
        $morgan->tools()->attach($tool->id);
        $queued = app(ToolDispatcher::class)->execute('memory_delete', $user, ['name' => 'secret.code'], $morgan);
        $this->assertTrue((bool) ($queued['pending_approval'] ?? false));
        $this->assertSame('1234', $this->memory($user, $morgan, null)->memory_get(['name' => 'secret.code'])['data']['value']);

        $this->assertTrue($this->memory($user, $morgan, null)->memory_delete(['name' => 'secret.code'])['success']);
        $this->assertFalse($this->memory($user, $morgan, null)->memory_get(['name' => 'secret.code'])['success']);
    }

    public function test_bad_input(): void
    {
        [$user, $morgan] = $this->fixture();
        $memory = $this->memory($user, $morgan, null);
        $this->assertFalse($memory->memory_save(['name' => '', 'value' => 'x'])['success']);
        $this->assertFalse($memory->memory_save(['name' => 'a', 'value' => ''])['success']);
        $this->assertFalse($memory->memory_save(['name' => str_repeat('n', 200), 'value' => 'x'])['success']);
        $this->assertFalse($memory->memory_save(['name' => 'a', 'value' => 'x', 'scope' => 'everyone'])['success']);
        $this->assertFalse((new MemoryExecutor(null))->memory_list([])['success']);
        $noAssistant = new MemoryExecutor($user);
        $this->assertFalse($noAssistant->memory_save(['name' => 'a', 'value' => 'x', 'scope' => 'assistant'])['success']);
        $this->assertTrue($noAssistant->memory_save(['name' => 'a', 'value' => 'x'])['success']);
    }

    /**
     * @return array{0:User,1:Assistant,2:Assistant}
     */
    private function fixture(): array
    {
        $user = User::factory()->create(['email' => 'mem-'.uniqid('', true).'@example.com']);
        $a = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Morgan', 'system_message' => 'x']);
        $b = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Other', 'system_message' => 'x']);

        return [$user, $a, $b];
    }

    private function memory(User $user, Assistant $assistant, ?Conversation $conversation): MemoryExecutor
    {
        $executor = new MemoryExecutor($user);
        $executor->setAssistant($assistant);
        $executor->setConversation($conversation);

        return $executor;
    }

    private function conversation(User $user): Conversation
    {
        return Conversation::query()->create(['id' => (string) Str::uuid(), 'title' => 'Chat', 'user_id' => $user->id]);
    }
}
