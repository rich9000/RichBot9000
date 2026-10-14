<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TeleprompterRoomService;
use Tests\TestCase;

class TeleprompterRoomTest extends TestCase
{
    private function actingUser(int $id): User
    {
        $user = new User([
            'name' => 'Prompter '.$id,
            'email' => 'prompter'.$id.'@example.com',
        ]);
        $user->id = $id;
        $user->setRelation('roles', collect());
        $user->setRelation('toolGroups', collect());

        return $user;
    }

    public function test_join_requires_auth(): void
    {
        $this->postJson('/api/teleprompter/join', ['code' => 'ABCDEF'])
            ->assertStatus(401);
    }

    public function test_join_requires_a_code(): void
    {
        $this->actingAs($this->actingUser(7), 'sanctum')
            ->postJson('/api/teleprompter/join', [])
            ->assertStatus(422);
    }

    public function test_join_miss_returns_404(): void
    {
        $this->actingAs($this->actingUser(7), 'sanctum')
            ->postJson('/api/teleprompter/join', ['code' => 'ABCDEF'])
            ->assertStatus(404)
            ->assertJson(['message' => 'That control code is not active.']);
    }

    public function test_join_hit_returns_control_ticket_for_owner(): void
    {
        $host = app(TeleprompterRoomService::class)->createRoom(11, false, 'Keynote');

        $this->actingAs($this->actingUser(11), 'sanctum')
            ->postJson('/api/teleprompter/join', ['code' => $host['code']])
            ->assertOk()
            ->assertJsonPath('code', $host['code'])
            ->assertJsonPath('room', $host['room'])
            ->assertJsonPath('role', 'control')
            ->assertJsonPath('name', 'Keynote')
            ->assertJsonStructure(['ticket']);
    }

    public function test_join_rejects_another_users_code(): void
    {
        $host = app(TeleprompterRoomService::class)->createRoom(11);

        $this->actingAs($this->actingUser(12), 'sanctum')
            ->postJson('/api/teleprompter/join', ['code' => $host['code']])
            ->assertStatus(404);
    }

    public function test_rooms_list_requires_auth(): void
    {
        $this->getJson('/api/teleprompter/rooms')
            ->assertStatus(401);
    }

    public function test_rooms_list_returns_the_users_sessions(): void
    {
        app(TeleprompterRoomService::class)->createRoom(42, false, 'Speech');

        $this->actingAs($this->actingUser(42), 'sanctum')
            ->getJson('/api/teleprompter/rooms')
            ->assertOk()
            ->assertJsonPath('rooms.0.name', 'Speech')
            ->assertJsonPath('rooms.0.host_online', true);
    }

    public function test_room_create_returns_code_and_host_ticket(): void
    {
        $this->actingAs($this->actingUser(42), 'sanctum')
            ->postJson('/api/teleprompter/room', ['name' => 'Podium'])
            ->assertOk()
            ->assertJsonPath('role', 'host')
            ->assertJsonPath('name', 'Podium')
            ->assertJsonStructure(['code', 'ticket', 'room']);
    }

    public function test_session_requires_auth(): void
    {
        $this->postJson('/api/teleprompter/session', [])
            ->assertStatus(401);
    }

    public function test_hear_requires_auth(): void
    {
        $this->postJson('/api/teleprompter/session/00000000-0000-4000-8000-000000000000/hear', ['text' => 'hello'])
            ->assertStatus(401);
    }

    public function test_stop_requires_auth(): void
    {
        $this->postJson('/api/teleprompter/session/00000000-0000-4000-8000-000000000000/stop', ['audio_ms' => 1000])
            ->assertStatus(401);
    }
}
