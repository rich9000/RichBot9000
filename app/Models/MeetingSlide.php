<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingSlide extends Model
{
    protected $fillable = [
        'meeting_agenda_item_id',
        'order',
        'kind',
        'title',
        'body',
        'image_path',
    ];

    protected $casts = [
        'order' => 'integer',
    ];

    protected $appends = ['image_url'];

    public function agendaItem(): BelongsTo
    {
        return $this->belongsTo(MeetingAgendaItem::class, 'meeting_agenda_item_id');
    }

    public function getImageUrlAttribute(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        return url('/storage/'.$this->image_path);
    }
}
