<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class UsagePageTest extends TestCase
{
    private function actingUser(int $id): User
    {
        $user = new User([
            'name' => 'Usage '.$id,
            'email' => 'usage'.$id.'@example.com',
        ]);
        $user->id = $id;
        $user->setRelation('roles', collect());
        $user->setRelation('toolGroups', collect());

        return $user;
    }

    public function test_usage_requires_auth(): void
    {
        $this->getJson('/api/usage')->assertStatus(401);
    }

    public function test_admin_usage_requires_auth(): void
    {
        $this->getJson('/api/admin/usage')->assertStatus(401);
    }

    public function test_admin_usage_rejects_non_admin(): void
    {
        $this->actingAs($this->actingUser(7), 'sanctum')
            ->getJson('/api/admin/usage')
            ->assertStatus(403);
    }

    public function test_usage_returns_breakdown_for_the_user(): void
    {
        $this->actingAs($this->actingUser(7), 'sanctum')
            ->getJson('/api/usage')
            ->assertOk()
            ->assertJsonPath('usage.events', 0)
            ->assertJsonPath('usage.tokens', 0)
            ->assertJsonStructure([
                'usage' => ['events', 'tokens', 'audio_ms', 'images', 'by_kind', 'by_type', 'by_model'],
                'conversation_tokens',
                'conversations',
                'budget',
                'ledger',
            ]);
    }
}
