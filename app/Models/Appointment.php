<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

class Appointment extends Model
{
    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'user_id',
        'title',
        'description',
        'start_time',
        'end_time',
        'all_day',
    ];

    /**
     * The attributes that should be cast to native types.
     */
    protected $casts = [
        'start_time' => 'datetime',
        'end_time'   => 'datetime',
        'all_day'    => 'boolean',
    ];

    /**
     * Keep wall-clock times (no Z) so the SPA datetime-local and toLocaleString round-trip.
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        $wall = Carbon::parse($date->format('Y-m-d H:i:s'), 'America/Chicago');

        return $wall->format('Y-m-d\TH:i:sP');
    }

    public static function resolveTimezone(?string $value): string
    {
        $raw = strtolower(trim((string) $value));
        $mapped = match (true) {
            $raw === '' => 'America/Chicago',
            in_array($raw, ['ct', 'cst', 'cdt', 'central', 'chicago', 'america/chicago'], true) => 'America/Chicago',
            in_array($raw, ['pt', 'pst', 'pdt', 'pacific', 'america/los_angeles'], true) => 'America/Los_Angeles',
            in_array($raw, ['et', 'est', 'edt', 'eastern', 'america/new_york'], true) => 'America/New_York',
            in_array($raw, ['mt', 'mst', 'mdt', 'mountain', 'america/denver'], true) => 'America/Denver',
            in_array($raw, ['utc', 'gmt', 'z'], true) => 'UTC',
            default => null,
        };
        if ($mapped) {
            return $mapped;
        }
        foreach (timezone_identifiers_list() as $id) {
            if (strcasecmp($id, trim((string) $value)) === 0) {
                return $id;
            }
        }

        return 'America/Chicago';
    }

    /**
     * Parse a datetime into a naive wall-clock string in the given zone.
     * Offset/Z values are converted into that zone first so "3pm CT" stays 15:00.
     */
    public static function parseWallClock(?string $value, ?string $timezone = null): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $tzName = self::resolveTimezone($timezone);
        $raw = trim($value);
        try {
            if (trim((string) $timezone) !== '' && preg_match('/^(.*?)([+-]\d{2}:?\d{2})$/', $raw, $match)) {
                $clock = Carbon::parse(trim($match[1]), $tzName);
                $instant = Carbon::parse($raw)->timezone($tzName);
                $dt = $clock->format('Y-m-d H:i') === $instant->format('Y-m-d H:i') ? $instant : $clock;
            } elseif (preg_match('/Z$|[+-]\d{2}:?\d{2}$/', $raw)) {
                $dt = Carbon::parse($raw)->timezone($tzName);
            } else {
                $dt = Carbon::parse($raw, $tzName);
            }

            return $dt->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return $raw;
        }
    }

    /**
     * Get the user that owns the appointment.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
