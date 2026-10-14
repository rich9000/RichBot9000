<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TokenBalance extends Model
{
    protected $fillable = [
        'user_id',
        'monthly_allotment',
        'period_start',
        'monthly_used',
        'rollover_balance',
        'unlimited',
    ];

    protected $casts = [
        'monthly_allotment' => 'integer',
        'period_start' => 'date',
        'monthly_used' => 'integer',
        'rollover_balance' => 'integer',
        'unlimited' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function effectiveAllotment(): int
    {
        if ($this->monthly_allotment !== null) {
            return max(0, (int) $this->monthly_allotment);
        }

        return max(0, (int) config('token_budget.default_monthly_allotment', 0));
    }

    public function monthlyRemaining(): int
    {
        return max(0, $this->effectiveAllotment() - (int) $this->monthly_used);
    }

    public function remaining(): int
    {
        if ($this->unlimited) {
            return PHP_INT_MAX;
        }

        return $this->monthlyRemaining() + (int) $this->rollover_balance;
    }
}
