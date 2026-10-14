<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Meeting extends Model
{
    protected $fillable = [
        'user_id',
        'title',
        'description',
        'starts_at',
        'duration_minutes',
        'status',
        'presenter_user_id',
        'current_agenda_item_id',
        'current_slide_id',
        'started_at',
        'ended_at',
        'takeaway_assistant_id',
        'takeaway_preset',
        'takeaway_prompt',
        'takeaway_run_at',
        'takeaway_conversation_id',
        'takeaway_error',
        'minutes',
        'after_assistant_id',
        'after_prompt',
        'after_playbook_id',
        'after_run_at',
        'after_conversation_id',
        'after_error',
        'report_body',
        'report_sent_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'takeaway_run_at' => 'datetime',
        'after_run_at' => 'datetime',
        'report_sent_at' => 'datetime',
        'duration_minutes' => 'integer',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function presenter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'presenter_user_id');
    }

    public function takeawayAssistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class, 'takeaway_assistant_id');
    }

    public function afterAssistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class, 'after_assistant_id');
    }

    public function afterPlaybook(): BelongsTo
    {
        return $this->belongsTo(AiPlaybook::class, 'after_playbook_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(MeetingMember::class);
    }

    public function agendaItems(): HasMany
    {
        return $this->hasMany(MeetingAgendaItem::class)->orderBy('order')->orderBy('id');
    }

    public function recordings(): HasMany
    {
        return $this->hasMany(MeetingRecording::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(MeetingEvent::class)->orderBy('at');
    }

    public function actionItems(): HasMany
    {
        return $this->hasMany(MeetingActionItem::class)->orderBy('order')->orderBy('id');
    }

    public function currentAgendaItem(): BelongsTo
    {
        return $this->belongsTo(MeetingAgendaItem::class, 'current_agenda_item_id');
    }

    public function currentSlide(): BelongsTo
    {
        return $this->belongsTo(MeetingSlide::class, 'current_slide_id');
    }

    /**
     * Store a real UTC instant. A value with no offset is America/Chicago wall time.
     */
    public static function parseInstant(?string $value, ?string $timezone = null): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $tzName = Appointment::resolveTimezone($timezone);
        $raw = trim($value);
        try {
            if (preg_match('/Z$|[+-]\d{2}:?\d{2}$/', $raw)) {
                $dt = Carbon::parse($raw)->utc();
            } else {
                $dt = Carbon::parse($raw, $tzName)->utc();
            }

            return $dt->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return $raw;
        }
    }

    public function chicagoLabel(string $attribute): string
    {
        $value = $this->{$attribute};
        if (! $value) {
            return '';
        }

        return $value->copy()->timezone('America/Chicago')->format('D, M j, Y g:i A T');
    }

    public function scheduleEnded(): bool
    {
        if (! $this->starts_at) {
            return false;
        }

        return $this->starts_at->copy()->addMinutes((int) ($this->duration_minutes ?: 60))->lte(now());
    }

    public function listBucket(): string
    {
        if ($this->status === 'live' && ! $this->scheduleEnded()) {
            return 'live';
        }
        if ($this->status === 'ended' || $this->scheduleEnded()) {
            return 'past';
        }

        return 'upcoming';
    }

    public function resolvedTakeawayAssistant(): ?Assistant
    {
        if ($this->takeaway_assistant_id) {
            return $this->takeawayAssistant ?: Assistant::find($this->takeaway_assistant_id);
        }

        return Assistant::query()->where('name', 'Meeting Takeaway')->first();
    }
}
