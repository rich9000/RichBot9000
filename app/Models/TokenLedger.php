<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TokenLedger extends Model
{
    protected $table = 'token_ledger';

    protected $fillable = [
        'user_id',
        'tokens',
        'type',
        'pack_id',
        'stripe_payment_id',
        'usage_event_id',
        'created_by',
        'note',
    ];

    protected $casts = [
        'tokens' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function usageEvent(): BelongsTo
    {
        return $this->belongsTo(UsageEvent::class);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function rowsForUser(int $userId, int $limit = 40): array
    {
        return static::query()
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (self $row) => [
                'id' => $row->id,
                'tokens' => (int) $row->tokens,
                'type' => $row->type,
                'pack_id' => $row->pack_id,
                'stripe_payment_id' => $row->stripe_payment_id,
                'note' => $row->note,
                'created_at' => $row->created_at,
            ])
            ->all();
    }
}
