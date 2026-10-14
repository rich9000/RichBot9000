<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Role;
use App\Models\TokenBalance;
use App\Models\User;
use App\Services\StripeGateway;
use App\Services\TokenBudget;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class TokenBudgetHttpTest extends TestCase
{
    use DatabaseTransactions;

    private function user(array $attrs = []): User
    {
        $user = User::factory()->create(array_merge([
            'email' => 'token-http-'.uniqid('', true).'@example.com',
        ], $attrs));
        $user->setRelation('roles', collect());
        $user->setRelation('toolGroups', collect());

        return $user;
    }

    private function admin(): User
    {
        $user = $this->user();
        $role = Role::query()->where('name', 'admin')->first();
        if (! $role) {
            $role = new Role();
            $role->name = 'admin';
            $role->save();
        }
        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->setRelation('roles', collect([$role]));

        return $user->fresh(['roles', 'toolGroups']);
    }

    public function test_empty_budget_blocks_messages_without_saving(): void
    {
        $user = $this->user();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 0, 'unlimited' => false]);
        $conversation = Conversation::create([
            'title' => 'Budget gate',
            'user_id' => $user->id,
            'type' => 'chat',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/conversations/'.$conversation->id.'/messages', [
                'message' => 'hello',
            ])
            ->assertStatus(402)
            ->assertJsonPath('code', 'token_budget_exceeded');

        $this->assertSame(0, Message::query()->where('conversation_id', $conversation->id)->count());
    }

    public function test_admin_grant_unblocks_and_allotment_updates(): void
    {
        $user = $this->user();
        $admin = $this->admin();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 0, 'unlimited' => false]);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/admin/users/'.$user->id.'/token-budget', [
                'monthly_allotment' => 250,
                'unlimited' => false,
            ])
            ->assertOk()
            ->assertJsonPath('budget.monthly_allotment', 250);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/users/'.$user->id.'/token-grants', [
                'tokens' => 40,
                'note' => 'test grant',
            ])
            ->assertOk()
            ->assertJsonPath('budget.rollover_balance', 40);

        $conversation = Conversation::create([
            'title' => 'After grant',
            'user_id' => $user->id,
            'type' => 'chat',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/conversations/'.$conversation->id.'/messages', [
                'message' => 'hello',
            ])
            ->assertStatus(422);

        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->count());
    }

    public function test_token_packs_and_purchase_confirm(): void
    {
        $user = $this->user();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 0, 'unlimited' => false]);

        $fake = new class extends StripeGateway
        {
            public array $created = [];

            public object $intent;

            public function purchasesEnabled(): bool
            {
                return true;
            }

            public function publishableKey(): ?string
            {
                return 'pk_test_fake';
            }

            public function createPaymentIntent(array $params): object
            {
                $this->created[] = $params;
                $this->intent = (object) [
                    'id' => 'pi_test_pack',
                    'client_secret' => 'secret_test',
                    'status' => 'requires_payment_method',
                    'metadata' => $params['metadata'] ?? [],
                ];

                return $this->intent;
            }

            public function retrievePaymentIntent(string $id): object
            {
                $this->intent->status = 'succeeded';
                $this->intent->id = $id;

                return $this->intent;
            }
        };
        $this->app->instance(StripeGateway::class, $fake);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/token-packs')
            ->assertOk()
            ->assertJsonPath('purchases_enabled', true)
            ->assertJsonPath('packs.0.id', 'starter');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/token-purchases', ['pack_id' => 'starter', 'amount' => 1])
            ->assertOk()
            ->assertJsonPath('payment_intent_id', 'pi_test_pack');

        $this->assertSame(500, $fake->created[0]['amount']);
        $this->assertSame('starter', $fake->created[0]['metadata']['pack_id']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/token-purchases/confirm', ['payment_intent_id' => 'pi_test_pack'])
            ->assertOk()
            ->assertJsonPath('budget.rollover_balance', 100000);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/token-purchases/confirm', ['payment_intent_id' => 'pi_test_pack'])
            ->assertOk()
            ->assertJsonPath('budget.rollover_balance', 100000);

        $this->assertSame(100000, (int) TokenBalance::query()->where('user_id', $user->id)->value('rollover_balance'));
    }

    public function test_non_admin_cannot_grant(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/admin/users/'.$user->id.'/token-grants', ['tokens' => 10])
            ->assertStatus(403);
    }
}
