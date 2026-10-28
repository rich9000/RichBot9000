<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Memory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MemoryPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_list_search_scope_and_pagination(): void
    {
        $user = $this->user();
        $assistant = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Morgan', 'system_message' => 'x']);
        foreach (range(1, 30) as $i) {
            Memory::query()->create(['user_id' => $user->id, 'assistant_id' => 0, 'name' => 'note.'.$i, 'value' => 'v'.$i]);
        }
        Memory::query()->create(['user_id' => $user->id, 'assistant_id' => $assistant->id, 'name' => 'customer.ethan.phone', 'value' => '816-555-0142']);
        Memory::query()->create(['user_id' => $this->user()->id, 'assistant_id' => 0, 'name' => 'customer.secret.phone', 'value' => 'not yours']);
        Sanctum::actingAs($user);

        $all = $this->getJson('/api/memories')->assertOk()->json();
        $this->assertSame(31, $all['pagination']['total']);
        $this->assertCount(25, $all['memories']);
        $this->assertSame(2, $all['pagination']['last_page']);
        $this->assertSame([['id' => $assistant->id, 'name' => 'Morgan']], $all['assistants']);

        $found = $this->getJson('/api/memories?q='.urlencode('customer.*.phone'))->json('memories');
        $this->assertSame(['customer.ethan.phone'], array_column($found, 'name'));
        $this->assertSame('Morgan', $found[0]['assistant']['name']);

        $this->assertSame(30, $this->getJson('/api/memories?scope=account')->json('pagination.total'));
        $this->assertSame(1, $this->getJson('/api/memories?assistant_id='.$assistant->id)->json('pagination.total'));
        $this->assertSame(0, $this->getJson('/api/memories?q=555&in=name')->json('pagination.total'));
        $this->assertSame(1, $this->getJson('/api/memories?q=555&in=value')->json('pagination.total'));
    }

    public function test_create_edit_delete_and_ownership(): void
    {
        $user = $this->user();
        $other = $this->user();
        $theirs = Memory::query()->create(['user_id' => $other->id, 'assistant_id' => 0, 'name' => 'x', 'value' => 'y']);
        Sanctum::actingAs($user);

        $id = $this->postJson('/api/memories', ['name' => 'rich.preference.callback_time', 'value' => 'after 3pm'])->assertCreated()->json('id');
        $this->postJson('/api/memories', ['name' => 'taken', 'value' => '1'])->assertCreated();
        $this->putJson('/api/memories/'.$id, ['name' => 'taken', 'value' => '2'])->assertStatus(422);
        $this->putJson('/api/memories/'.$id, ['value' => 'after 4pm'])->assertOk()->assertJson(['value' => 'after 4pm']);

        $this->putJson('/api/memories/'.$theirs->id, ['value' => 'mine now'])->assertNotFound();
        $this->deleteJson('/api/memories/'.$theirs->id)->assertNotFound();
        $this->getJson('/api/memories?user_id='.$other->id)->assertForbidden();
        $this->assertSame('y', $theirs->fresh()->value);

        $this->deleteJson('/api/memories/'.$id)->assertNoContent();
        $this->assertNull(Memory::query()->find($id));
    }

    public function test_admins_can_view_another_account(): void
    {
        $admin = $this->user(true);
        $other = $this->user();
        Memory::query()->create(['user_id' => $other->id, 'assistant_id' => 0, 'name' => 'phone.morgan.note', 'value' => 'saved on a call']);
        Sanctum::actingAs($admin);

        $data = $this->getJson('/api/memories?user_id='.$other->id)->assertOk()->json();
        $this->assertSame(['phone.morgan.note'], array_column($data['memories'], 'name'));
        $this->assertSame($other->id, $data['account']['id']);
    }

    public function test_needs_a_login(): void
    {
        $this->getJson('/api/memories')->assertUnauthorized();
    }

    private function user(bool $admin = false): User
    {
        $user = User::factory()->create(['email' => 'mempage-'.uniqid('', true).'@example.com']);
        if ($admin) {
            $user->roles()->attach(Role::query()->where('name', 'admin')->value('id'));
        }

        return $user->fresh();
    }
}
