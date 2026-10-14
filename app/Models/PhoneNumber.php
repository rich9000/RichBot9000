<?php

namespace App\Models;

use App\Services\Twilio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * A line the app can call from or answer on.
 *
 * access:
 *   system  — only the app. Hidden from user pickers. user_id stays empty.
 *   private — only the owner.
 *   public  — any signed-in user may select it. user_id is who manages it.
 *
 * direction: inbound, outbound, or both.
 *
 * provider is twilio or sip_max_uc. Shared facts are columns. Provider details
 * live in settings. The SIP password or a per-number Twilio token lives in secret.
 *
 * settings for twilio: account_sid, voice_url
 * settings for sip_max_uc: host, port, transport, username, realm, contact_port,
 *   expires, public_did, qop, digest
 */
class PhoneNumber extends Model
{
    public const ACCESS_SYSTEM = 'system';

    public const ACCESS_PRIVATE = 'private';

    public const ACCESS_PUBLIC = 'public';

    public const PROVIDER_TWILIO = 'twilio';

    public const PROVIDER_SIP_MAX_UC = 'sip_max_uc';

    public const DIRECTION_INBOUND = 'inbound';

    public const DIRECTION_OUTBOUND = 'outbound';

    public const DIRECTION_BOTH = 'both';

    protected $fillable = [
        'user_id',
        'access',
        'provider',
        'direction',
        'name',
        'number',
        'e164',
        'is_default',
        'is_active',
        'description',
        'secret',
        'settings',
    ];

    protected $hidden = [
        'secret',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'secret' => 'encrypted',
        'settings' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (PhoneNumber $row) {
            if ($row->access === self::ACCESS_SYSTEM) {
                $row->user_id = null;
            }
            if ($row->provider === self::PROVIDER_TWILIO) {
                $row->e164 = Twilio::formatPhoneNumber($row->number);
            } else {
                $did = (string) ($row->settings['public_did'] ?? '');
                $row->e164 = $did !== '' ? Twilio::formatPhoneNumber($did) : null;
            }
            if ($row->is_default) {
                static::query()
                    ->when($row->id, fn ($query) => $query->where('id', '!=', $row->id))
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allowsInbound(): bool
    {
        return in_array($this->direction, [self::DIRECTION_INBOUND, self::DIRECTION_BOTH], true);
    }

    public function allowsOutbound(): bool
    {
        return in_array($this->direction, [self::DIRECTION_OUTBOUND, self::DIRECTION_BOTH], true);
    }

    public function canBeChosenBy(?User $user): bool
    {
        if (! $user || ! $this->is_active) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }
        if ($this->access === self::ACCESS_PUBLIC) {
            return true;
        }

        return $this->access === self::ACCESS_PRIVATE && (int) $this->user_id === (int) $user->id;
    }

    public function scopeSelectable(Builder $query, User $user): Builder
    {
        $query->where('is_active', true);
        if ($user->isAdmin()) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($user) {
            $inner->where('access', self::ACCESS_PUBLIC)
                ->orWhere(function (Builder $own) use ($user) {
                    $own->where('access', self::ACCESS_PRIVATE)
                        ->where('user_id', $user->id);
                });
        });
    }

    public function scopeForDirection(Builder $query, ?string $direction): Builder
    {
        if ($direction === self::DIRECTION_INBOUND) {
            return $query->whereIn('direction', [self::DIRECTION_INBOUND, self::DIRECTION_BOTH]);
        }
        if ($direction === self::DIRECTION_OUTBOUND) {
            return $query->whereIn('direction', [self::DIRECTION_OUTBOUND, self::DIRECTION_BOTH]);
        }

        return $query;
    }

    /**
     * Twilio caller id when a screen does not pick a line.
     * Uses the system default when that row is an outbound Twilio number.
     */
    public static function twilioCallerId(): string
    {
        $row = static::query()
            ->where('is_default', true)
            ->where('is_active', true)
            ->where('provider', self::PROVIDER_TWILIO)
            ->whereIn('direction', [self::DIRECTION_OUTBOUND, self::DIRECTION_BOTH])
            ->first();
        $raw = $row ? ($row->e164 ?: $row->number) : (string) env('TWILIO_FROM');

        return Twilio::formatPhoneNumber($raw) ?: (string) $raw;
    }

    public static function callerIdFor(?User $user, ?int $id): string
    {
        if (! $id) {
            return static::twilioCallerId();
        }
        $row = static::query()->whereKey($id)->first();
        if (! $row || ! $row->canBeChosenBy($user) || $row->provider !== self::PROVIDER_TWILIO || ! $row->allowsOutbound()) {
            throw ValidationException::withMessages([
                'from_phone_number_id' => 'Pick a Twilio number you can call from.',
            ]);
        }

        return Twilio::formatPhoneNumber($row->e164 ?: $row->number) ?: (string) $row->number;
    }

    public function dialNumbers(): array
    {
        $out = array_filter([
            $this->number,
            $this->e164,
            $this->settings['public_did'] ?? null,
        ]);

        return array_values(array_unique(array_map('strval', $out)));
    }

    public function toListArray(): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'owner' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ] : null,
            'access' => $this->access,
            'provider' => $this->provider,
            'direction' => $this->direction,
            'name' => $this->name,
            'number' => $this->number,
            'e164' => $this->e164,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'description' => $this->description,
            'has_secret' => (string) ($this->attributes['secret'] ?? '') !== '',
            'settings' => $this->settings ?: [],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
