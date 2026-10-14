<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MeetingActionItem extends Model
{
    protected $fillable = [
        'meeting_id',
        'title',
        'details',
        'assignee_user_id',
        'assignee_member_id',
        'assignee_name',
        'assignee_email',
        'due_on',
        'status',
        'task_id',
        'order',
    ];

    protected $casts = [
        'due_on' => 'date',
        'order' => 'integer',
    ];

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }

    public function assigneeUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }

    public function assigneeMember(): BelongsTo
    {
        return $this->belongsTo(MeetingMember::class, 'assignee_member_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
