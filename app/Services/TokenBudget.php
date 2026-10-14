<?php

namespace App\Services;

use App\Exceptions\TokenBudgetExceeded;
use App\Models\TokenBalance;
use App\Models\TokenLedger;
use App\Models\UsageEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class TokenBudget
{
    public static function enabled(): bool
    {
        return (bool) config('token_budget.enabled', true);
    }

    public static function currentPeriodStart(?Carbon $now = null): string
    {
        return ($now ?: now())->copy()->startOfMonth()->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(?int $userId, bool $persist = true): array
    {
        if (! $userId) {
            return self::emptySnapshot();
        }

        if (! self::enabled()) {
            return self::disabledSnapshot($userId);
        }

        $user = User::query()->with('roles')->find($userId);
        if (! $user) {
            return self::virtualSnapshot($userId);
        }

        $balance = $persist
            ? self::ensure($user)
            : TokenBalance::query()->where('user_id', $userId)->first();

        if (! $balance) {
            return self::virtualSnapshot($userId, $user);
        }

        if ($persist) {
            self::withLockedBalance($userId, function (TokenBalance $row) {
                self::resetPeriodIfNeeded($row);
            });
            $balance = TokenBalance::query()->where('user_id', $userId)->first() ?: $balance;
        }

        return self::formatBalance($user, $balance);
    }

    public static function assertCanSpend(?int $userId = null): void
    {
        if (! self::enabled()) {
            return;
        }

        $userId = $userId ?: UsageContext::userId();
        if (! $userId) {
            throw new TokenBudgetExceeded(
                self::emptySnapshot(),
                'This AI call has no user, so it was refused.'
            );
        }

        $user = User::query()->with('roles')->find($userId);
        if (! $user) {
            throw new TokenBudgetExceeded(
                self::emptySnapshot(),
                'This AI call has no user, so it was refused.'
            );
        }

        $budget = self::withLockedBalance($userId, function (TokenBalance $balance) use ($user) {
            self::resetPeriodIfNeeded($balance);
            if ($balance->unlimited) {
                return self::formatBalance($user, $balance);
            }
            if ($balance->remaining() <= 0) {
                return self::formatBalance($user, $balance);
            }

            return null;
        });

        if (is_array($budget) && ($budget['remaining'] ?? 1) <= 0 && empty($budget['unlimited'])) {
            throw new TokenBudgetExceeded($budget);
        }
    }

    public static function allowSpend(?int $userId = null): bool
    {
        try {
            self::assertCanSpend($userId);

            return true;
        } catch (TokenBudgetExceeded) {
            return false;
        }
    }

    public static function settle(?UsageEvent $event): void
    {
        if (! $event || ! self::enabled()) {
            return;
        }

        $userId = $event->user_id ?: UsageContext::userId();
        if (! $userId) {
            return;
        }

        $cost = self::costOf($event);
        if ($cost < 1) {
            return;
        }

        $user = User::query()->with('roles')->find($userId);
        if (! $user) {
            return;
        }

        try {
            self::withLockedBalance($userId, function (TokenBalance $balance) use ($user, $cost, $event) {
                self::resetPeriodIfNeeded($balance);
                if ($balance->unlimited) {
                    return;
                }

                $fromMonthly = min($cost, $balance->monthlyRemaining());
                $fromRollover = $cost - $fromMonthly;
                $balance->monthly_used = (int) $balance->monthly_used + $fromMonthly;
                $balance->rollover_balance = (int) $balance->rollover_balance - $fromRollover;
                $balance->save();

                TokenLedger::create([
                    'user_id' => $user->id,
                    'tokens' => -$cost,
                    'type' => 'usage',
                    'usage_event_id' => $event->id,
                    'note' => $event->kind ?: 'usage',
                ]);
            });
        } catch (Throwable $e) {
            Log::warning('token budget settle failed', [
                'error' => $e->getMessage(),
                'user_id' => $userId,
                'usage_event_id' => $event->id,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function grant(User $user, int $tokens, ?string $note = null, ?User $actor = null): array
    {
        if ($tokens === 0) {
            throw new InvalidArgumentException('Grant amount cannot be zero.');
        }

        return self::withLockedBalance((int) $user->id, function (TokenBalance $balance) use ($user, $tokens, $note, $actor) {
            self::resetPeriodIfNeeded($balance);
            $balance->rollover_balance = (int) $balance->rollover_balance + $tokens;
            $balance->save();

            TokenLedger::create([
                'user_id' => $user->id,
                'tokens' => $tokens,
                'type' => $tokens > 0 ? 'admin_grant' : 'adjustment',
                'created_by' => $actor?->id,
                'note' => $note,
            ]);

            return self::formatBalance($user->loadMissing('roles'), $balance->fresh() ?: $balance);
        });
    }

    /**
     * @param  array{monthly_allotment?: int|null, unlimited?: bool}  $fields
     * @return array<string, mixed>
     */
    public static function setAllotment(User $user, array $fields): array
    {
        return self::withLockedBalance((int) $user->id, function (TokenBalance $balance) use ($user, $fields) {
            self::resetPeriodIfNeeded($balance);
            if (array_key_exists('monthly_allotment', $fields)) {
                $value = $fields['monthly_allotment'];
                $balance->monthly_allotment = $value === null ? null : max(0, (int) $value);
            }
            if (array_key_exists('unlimited', $fields)) {
                $balance->unlimited = (bool) $fields['unlimited'];
            }
            $balance->save();

            return self::formatBalance($user->loadMissing('roles'), $balance->fresh() ?: $balance);
        });
    }

    /**
     * @param  array{id: string, tokens: int, name?: string}  $pack
     * @return array<string, mixed>
     */
    public static function creditPurchase(User $user, array $pack, string $paymentIntentId): array
    {
        $tokens = max(0, (int) ($pack['tokens'] ?? 0));
        if ($tokens < 1 || $paymentIntentId === '') {
            throw new InvalidArgumentException('Invalid token pack purchase.');
        }

        return self::withLockedBalance((int) $user->id, function (TokenBalance $balance) use ($user, $pack, $tokens, $paymentIntentId) {
            $existing = TokenLedger::query()->where('stripe_payment_id', $paymentIntentId)->first();
            if ($existing) {
                return self::formatBalance($user->loadMissing('roles'), $balance);
            }

            try {
                TokenLedger::create([
                    'user_id' => $user->id,
                    'tokens' => $tokens,
                    'type' => 'purchase',
                    'pack_id' => (string) ($pack['id'] ?? ''),
                    'stripe_payment_id' => $paymentIntentId,
                    'note' => $pack['name'] ?? ($pack['id'] ?? 'purchase'),
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                return self::formatBalance($user->loadMissing('roles'), $balance->fresh() ?: $balance);
            }

            self::resetPeriodIfNeeded($balance);
            $balance->rollover_balance = (int) $balance->rollover_balance + $tokens;
            $balance->save();

            return self::formatBalance($user->loadMissing('roles'), $balance->fresh() ?: $balance);
        });
    }

    public static function resetDuePeriods(): int
    {
        $period = self::currentPeriodStart();
        $ids = TokenBalance::query()
            ->where('period_start', '<', $period)
            ->pluck('user_id');

        $count = 0;
        foreach ($ids as $userId) {
            self::withLockedBalance((int) $userId, function (TokenBalance $balance) use (&$count) {
                if (self::resetPeriodIfNeeded($balance)) {
                    $count++;
                }
            });
        }

        return $count;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function snapshotsForUserIds(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (! $userIds) {
            return [];
        }

        $balances = TokenBalance::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $out = [];
        foreach ($userIds as $id) {
            $balance = $balances->get($id);
            if (! $balance) {
                $out[$id] = self::virtualSnapshot($id);
                continue;
            }
            $out[$id] = [
                'remaining' => $balance->unlimited ? null : $balance->remaining(),
                'unlimited' => (bool) $balance->unlimited,
                'monthly_allotment' => $balance->effectiveAllotment(),
                'monthly_used' => (int) $balance->monthly_used,
                'rollover_balance' => (int) $balance->rollover_balance,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function pack(?string $id): ?array
    {
        $packs = config('token_budget.packs', []);
        if (! is_array($packs)) {
            return null;
        }
        $pack = $packs[$id] ?? null;
        if (! is_array($pack) || empty($pack['id'])) {
            foreach ($packs as $row) {
                if (is_array($row) && ($row['id'] ?? null) === $id) {
                    $pack = $row;
                    break;
                }
            }
        }
        if (! is_array($pack) || empty($pack['id'])) {
            return null;
        }

        return [
            'id' => (string) $pack['id'],
            'name' => (string) ($pack['name'] ?? $pack['id']),
            'tokens' => (int) ($pack['tokens'] ?? 0),
            'price_cents' => (int) ($pack['price_cents'] ?? 0),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function packs(): array
    {
        $packs = config('token_budget.packs', []);
        if (! is_array($packs)) {
            return [];
        }

        return array_values(array_filter(array_map(function ($pack) {
            if (! is_array($pack) || empty($pack['id'])) {
                return null;
            }

            return [
                'id' => (string) $pack['id'],
                'name' => (string) ($pack['name'] ?? $pack['id']),
                'tokens' => (int) ($pack['tokens'] ?? 0),
                'price_cents' => (int) ($pack['price_cents'] ?? 0),
            ];
        }, $packs)));
    }

    public static function costOf(UsageEvent $event): int
    {
        $tokens = max(0, (int) ($event->total_tokens ?? 0));
        $images = max(0, (int) ($event->images ?? 0));
        $audioMs = max(0, (int) ($event->audio_ms ?? 0));
        $imageRate = max(0, (int) config('token_budget.equivalents.image', 4000));
        $audioRate = max(0, (int) config('token_budget.equivalents.audio_ms', 16));

        return $tokens + ($images * $imageRate) + ($audioMs * $audioRate);
    }

    /**
     * @template T
     * @param  callable(TokenBalance): T  $callback
     * @return T
     */
    private static function withLockedBalance(int $userId, callable $callback): mixed
    {
        return DB::transaction(function () use ($userId, $callback) {
            $user = User::query()->with('roles')->find($userId);
            if (! $user) {
                throw new InvalidArgumentException('User not found for token budget.');
            }
            self::ensure($user);
            $balance = TokenBalance::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();
            if (! $balance) {
                throw new InvalidArgumentException('Token balance missing.');
            }

            return $callback($balance);
        });
    }

    private static function ensure(User $user): TokenBalance
    {
        $period = self::currentPeriodStart();
        $balance = TokenBalance::firstOrCreate(
            ['user_id' => $user->id],
            [
                'monthly_allotment' => null,
                'period_start' => $period,
                'monthly_used' => 0,
                'rollover_balance' => 0,
                'unlimited' => self::defaultUnlimited($user),
            ]
        );

        if ($balance->wasRecentlyCreated) {
            TokenLedger::create([
                'user_id' => $user->id,
                'tokens' => max(0, (int) config('token_budget.default_monthly_allotment', 0)),
                'type' => 'monthly_grant',
                'note' => 'Initial monthly allotment',
            ]);
        }

        return $balance;
    }

    private static function resetPeriodIfNeeded(TokenBalance $balance): bool
    {
        $period = self::currentPeriodStart();
        $current = $balance->period_start?->toDateString();
        if ($current === $period) {
            return false;
        }

        $allotment = $balance->effectiveAllotment();
        $unused = $balance->monthlyRemaining();
        if ($unused > 0 && ! $balance->unlimited) {
            TokenLedger::create([
                'user_id' => $balance->user_id,
                'tokens' => -$unused,
                'type' => 'monthly_expire',
                'note' => 'Unused monthly tokens expired',
            ]);
        }

        $balance->monthly_used = 0;
        $balance->period_start = $period;
        $balance->save();

        TokenLedger::create([
            'user_id' => $balance->user_id,
            'tokens' => $allotment,
            'type' => 'monthly_grant',
            'note' => 'Monthly allotment',
        ]);

        return true;
    }

    private static function defaultUnlimited(User $user): bool
    {
        $roles = config('token_budget.unlimited_roles', ['admin', 'system']);
        if (! is_array($roles) || ! $roles) {
            return false;
        }

        return $user->hasRole($roles);
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatBalance(User $user, TokenBalance $balance): array
    {
        $allotment = $balance->effectiveAllotment();
        $unlimited = (bool) $balance->unlimited;
        $remaining = $unlimited ? null : $balance->remaining();

        return [
            'enabled' => self::enabled(),
            'user_id' => (int) $user->id,
            'unlimited' => $unlimited,
            'paused' => ! $unlimited && self::enabled() && (int) $remaining <= 0,
            'remaining' => $remaining,
            'monthly_allotment' => $allotment,
            'monthly_allotment_override' => $balance->monthly_allotment,
            'monthly_used' => (int) $balance->monthly_used,
            'monthly_remaining' => $unlimited ? null : $balance->monthlyRemaining(),
            'rollover_balance' => (int) $balance->rollover_balance,
            'period_start' => $balance->period_start?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptySnapshot(): array
    {
        return [
            'enabled' => self::enabled(),
            'user_id' => null,
            'unlimited' => true,
            'paused' => false,
            'remaining' => null,
            'monthly_allotment' => (int) config('token_budget.default_monthly_allotment', 0),
            'monthly_allotment_override' => null,
            'monthly_used' => 0,
            'monthly_remaining' => null,
            'rollover_balance' => 0,
            'period_start' => self::currentPeriodStart(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function disabledSnapshot(int $userId): array
    {
        return array_merge(self::emptySnapshot(), [
            'enabled' => false,
            'user_id' => $userId,
            'unlimited' => true,
            'paused' => false,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function virtualSnapshot(int $userId, ?User $user = null): array
    {
        $unlimited = $user ? self::defaultUnlimited($user) : false;
        $allotment = max(0, (int) config('token_budget.default_monthly_allotment', 0));

        return [
            'enabled' => self::enabled(),
            'user_id' => $userId,
            'unlimited' => $unlimited,
            'paused' => ! $unlimited && self::enabled() && $allotment <= 0,
            'remaining' => $unlimited ? null : $allotment,
            'monthly_allotment' => $allotment,
            'monthly_allotment_override' => null,
            'monthly_used' => 0,
            'monthly_remaining' => $unlimited ? null : $allotment,
            'rollover_balance' => 0,
            'period_start' => self::currentPeriodStart(),
        ];
    }
}
