<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Command;
use App\Models\RemoteRichbot;
use App\Models\Role;
use App\Models\User;
use App\Services\RemoteRichbotAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RemoteRichbotAccessTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private User $stranger;

    private RemoteRichbot $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'rr-owner-'.uniqid('', true).'@example.com']);
        $this->stranger = User::factory()->create(['email' => 'rr-other-'.uniqid('', true).'@example.com']);
        $this->device = RemoteRichbot::query()->create([
            'remote_richbot_id' => (string) Str::uuid(),
            'name' => 'Kiosk test',
            'status' => 'online',
            'user_id' => $this->owner->id,
            'last_seen' => now(),
        ]);
    }

    public function test_a_stranger_cannot_see_or_drive_someone_elses_device(): void
    {
        Sanctum::actingAs($this->stranger);
        $id = $this->device->id;
        $uuid = $this->device->remote_richbot_id;

        $this->getJson("/api/remote-richbots/{$id}")->assertNotFound();
        $this->postJson("/api/remote-richbots/{$id}/command", ['command' => 'speak'])->assertNotFound();
        $this->patchJson("/api/remote-richbots/{$id}/settings", ['name' => 'Mine now'])->assertNotFound();
        $this->postJson("/api/remote-richbots/{$id}/attach", ['assistant_id' => null])->assertNotFound();
        $this->getJson("/api/remote-richbot/{$id}/triggers")->assertNotFound();
        $this->getJson("/api/remote-richbots/{$uuid}/commands")->assertJson(['status' => 'unknown_id', 'commands' => []]);
        $this->postJson("/api/remote-richbots/{$uuid}/events", ['event_type' => 'x'])->assertNotFound();
        $this->postJson('/api/remote-richbots/register', ['remote_richbot_id' => $uuid])->assertForbidden();
        $this->assertNotContains($id, collect($this->getJson('/api/remote-richbots')->json())->pluck('id')->all());

        $command = Command::query()->create(['remote_richbot_id' => $id, 'richbot_id' => $id, 'command' => 'speak', 'status' => 'pending']);
        $this->putJson("/api/remote-richbot/command/{$command->id}", ['status' => 'completed'])->assertNotFound();
        $this->assertSame('pending', $command->fresh()->status);
        $this->assertSame('Kiosk test', $this->device->fresh()->name);
    }

    public function test_the_owner_can_use_the_device_and_media_is_linked(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->owner);
        $id = $this->device->id;
        $uuid = $this->device->remote_richbot_id;

        $this->getJson("/api/remote-richbots/{$id}")->assertOk();
        $this->postJson("/api/remote-richbots/{$id}/command", ['command' => 'speak'])->assertOk();
        $this->getJson("/api/remote-richbots/{$uuid}/commands")->assertJson(['status' => 'success']);
        $this->postJson('/api/remote-richbots/register', ['remote_richbot_id' => $uuid])->assertOk();

        $this->post("/api/remote-richbots/{$uuid}/media", ['image' => UploadedFile::fake()->image('card.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(1, $this->device->media()->count());

        $this->post("/api/remote-richbots/{$uuid}/media", ['image' => UploadedFile::fake()->create('evil.html', 1, 'text/html')], ['Accept' => 'application/json'])->assertStatus(422);

        $command = $this->device->commands()->first();
        $this->putJson("/api/remote-richbot/command/{$command->id}", ['status' => 'whatever'])->assertStatus(422);
        $this->putJson("/api/remote-richbot/command/{$command->id}", ['status' => 'completed'])->assertOk();
    }

    public function test_attaching_needs_an_allowed_non_admin_assistant(): void
    {
        Sanctum::actingAs($this->owner);
        $private = Assistant::query()->create(['user_id' => $this->stranger->id, 'name' => 'Not yours', 'is_public' => false, 'system_message' => 'Test.']);
        $mine = Assistant::query()->create(['user_id' => $this->owner->id, 'name' => 'Mine', 'is_public' => false, 'system_message' => 'Test.']);
        config(['services.admin_caller.assistant_id' => $mine->id, 'services.admin_caller.modes' => []]);

        $this->postJson("/api/remote-richbots/{$this->device->id}/attach", ['assistant_id' => $private->id])->assertForbidden();
        $this->postJson("/api/remote-richbots/{$this->device->id}/attach", ['assistant_id' => $mine->id])->assertForbidden();

        config(['services.admin_caller.assistant_id' => null]);
        $this->postJson("/api/remote-richbots/{$this->device->id}/attach", ['assistant_id' => $mine->id])->assertOk();
        $this->assertSame($mine->id, $this->device->fresh()->assistant_id);
    }

    public function test_access_rules(): void
    {
        $access = app(RemoteRichbotAccess::class);
        $admin = User::factory()->create(['email' => 'rr-admin-'.uniqid('', true).'@example.com']);
        $admin->roles()->attach(Role::query()->where('name', 'admin')->value('id'));
        $unowned = RemoteRichbot::query()->create(['remote_richbot_id' => (string) Str::uuid(), 'name' => 'Unowned', 'status' => 'new']);

        $this->assertTrue($access->canUse($this->owner, $this->device));
        $this->assertFalse($access->canUse($this->stranger, $this->device));
        $this->assertTrue($access->canUse($admin->fresh(), $this->device));
        $this->assertFalse($access->canUse($this->stranger, $unowned));
        $this->assertTrue($access->canClaim($this->stranger, $unowned));
        $this->assertFalse($access->canClaim($this->stranger, $this->device));
        $this->assertFalse($access->canClaim(null, $unowned));

        $public = Assistant::query()->create(['user_id' => $this->owner->id, 'name' => 'Public', 'is_public' => true, 'system_message' => 'Test.']);
        $private = Assistant::query()->create(['user_id' => $this->owner->id, 'name' => 'Private', 'is_public' => false, 'system_message' => 'Test.']);
        $this->assertTrue($access->mayStartAssistant(null, $public->id));
        $this->assertFalse($access->mayStartAssistant(null, $private->id));
        $this->assertTrue($access->mayStartAssistant($this->owner, $private->id));
        $this->assertFalse($access->mayStartAssistant($this->stranger, $private->id));
        config(['services.admin_caller.modes' => ['lean' => $public->id]]);
        $this->assertFalse($access->mayStartAssistant($this->owner, $public->id));
        $this->assertFalse($access->mayStartAssistant(null, 'abc'));
    }
}
