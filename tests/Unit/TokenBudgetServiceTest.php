<?php

namespace Tests\Unit;

use App\Exceptions\TokenBudgetExceeded;
use App\Models\TokenBalance;
use App\Models\TokenLedger;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\TokenBudget;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class TokenBudgetServiceTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        $user = User::factory()->create([
            'email' => 'token-budget-'.uniqid('', true).'@example.com',
        ]);
        $user->setRelation('roles', collect());
        $user->setRelation('toolGroups', collect());

        return $user;
    }

    public function test_spend_uses_monthly_then_rollover(): void
    {
        $user = $this->user();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 100, 'unlimited' => false]);
        TokenBudget::grant($user, 40, 'top-up');

        $first = UsageEvent::create([
            'user_id' => $user->id,
            'kind' => 'chat',
            'total_tokens' => 80,
            'provider' => 'openai',
        ]);
        TokenBudget::settle($first);

        $balance = TokenBalance::query()->where('user_id', $user->id)->first();
        $this->assertSame(80, (int) $balance->monthly_used);
        $this->assertSame(40, (int) $balance->rollover_balance);

        $second = UsageEvent::create([
            'user_id' => $user->id,
            'kind' => 'chat',
            'total_tokens' => 50,
            'provider' => 'openai',
        ]);
        TokenBudget::settle($second);

        $balance->refresh();
        $this->assertSame(100, (int) $balance->monthly_used);
        $this->assertSame(10, (int) $balance->rollover_balance);
        $this->assertSame(10, $balance->remaining());
    }

    public function test_images_and_audio_convert_to_token_equivalents(): void
    {
        config([
            'token_budget.equivalents.image' => 4000,
            'token_budget.equivalents.audio_ms' => 16,
        ]);
        $event = new UsageEvent([
            'images' => 2,
            'audio_ms' => 10,
            'total_tokens' => 5,
        ]);

        $this->assertSame(5 + 8000 + 160, TokenBudget::costOf($event));
    }

    public function test_unlimited_and_disabled_skip_assert(): void
    {
        $user = $this->user();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 0, 'unlimited' => true]);
        TokenBudget::assertCanSpend((int) $user->id);
        $this->assertTrue(TokenBudget::snapshot((int) $user->id)['unlimited']);

        config(['token_budget.enabled' => false]);
        TokenBudget::setAllotment($user, ['unlimited' => false, 'monthly_allotment' => 0]);
        TokenBudget::assertCanSpend((int) $user->id);
        $this->assertFalse(TokenBudget::snapshot((int) $user->id)['paused']);
    }

    public function test_assert_throws_when_empty(): void
    {
        $user = $this->user();
        config(['token_budget.enabled' => true]);
        TokenBudget::setAllotment($user, ['monthly_allotment' => 0, 'unlimited' => false]);

        $this->expectException(TokenBudgetExceeded::class);
        TokenBudget::assertCanSpend((int) $user->id);
    }

    public function test_concurrent_empty_asserts_both_fail(): void
    {
        $user = $this->user();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 0, 'unlimited' => false]);

        $failed = 0;
        try {
            TokenBudget::assertCanSpend((int) $user->id);
        } catch (TokenBudgetExceeded) {
            $failed++;
        }
        try {
            TokenBudget::assertCanSpend((int) $user->id);
        } catch (TokenBudgetExceeded) {
            $failed++;
        }

        $this->assertSame(2, $failed);
    }

    public function test_period_reset_expires_unused_monthly_and_keeps_rollover(): void
    {
        $user = $this->user();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 100, 'unlimited' => false]);
        TokenBudget::grant($user, 25, 'keep');

        $event = UsageEvent::create([
            'user_id' => $user->id,
            'kind' => 'chat',
            'total_tokens' => 10,
            'provider' => 'openai',
        ]);
        TokenBudget::settle($event);

        $balance = TokenBalance::query()->where('user_id', $user->id)->first();
        $balance->period_start = now()->subMonth()->startOfMonth()->toDateString();
        $balance->save();

        $this->assertSame(1, TokenBudget::resetDuePeriods());

        $balance->refresh();
        $this->assertSame(0, (int) $balance->monthly_used);
        $this->assertSame(25, (int) $balance->rollover_balance);
        $this->assertSame(now()->startOfMonth()->toDateString(), $balance->period_start->toDateString());
        $this->assertTrue(TokenLedger::query()->where('user_id', $user->id)->where('type', 'monthly_expire')->exists());
        $this->assertSame(125, $balance->remaining());
    }

    public function test_purchase_credit_is_idempotent(): void
    {
        $user = $this->user();
        TokenBudget::setAllotment($user, ['monthly_allotment' => 0, 'unlimited' => false]);
        $pack = ['id' => 'starter', 'name' => 'Starter', 'tokens' => 100000];

        TokenBudget::creditPurchase($user, $pack, 'pi_test_same');
        TokenBudget::creditPurchase($user, $pack, 'pi_test_same');

        $balance = TokenBalance::query()->where('user_id', $user->id)->first();
        $this->assertSame(100000, (int) $balance->rollover_balance);
        $this->assertSame(1, TokenLedger::query()->where('stripe_payment_id', 'pi_test_same')->count());
    }
}
