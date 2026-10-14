<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ScheduledCronbot extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'scheduled_cronbots';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'user_id',
        'assistant_id',
        'name',
        'description',
        'conversation_path_id',
        'prompt',
        'tools',
        'is_repeating',
    //    'repeat_interval',
        'schedule',
        'scheduling_metadata',
        'next_run_at',
        'last_run_at',
        'end_at',
        'fail_tool_id',
        'success_tool_id',
        'pause_tool_id',
        'is_active',
        'type',
        'status',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'is_repeating' => 'boolean',
        'tools' => 'array',
        'scheduling_metadata' => 'array',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
        'end_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    /**
     * Get the user who owns the task.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the assistant assigned to the task.
     */
    public function assistant()
    {
        return $this->belongsTo(Assistant::class);
    }

    /**
     * Get the conversation path assigned to the task.
     */
    public function conversationPath()
    {
        return $this->belongsTo(ConversationPath::class);
    }

    /**
     * Get the tool executed on failure.
     */
    public function failTool()
    {
        return $this->belongsTo(Tool::class, 'fail_tool_id');
    }

    /**
     * Get the tool executed on success.
     */
    public function successTool()
    {
        return $this->belongsTo(Tool::class, 'success_tool_id');
    }

    /**
     * Get the tool executed when paused.
     */
    public function pauseTool()
    {
        return $this->belongsTo(Tool::class, 'pause_tool_id');
    }

    public function runs()
    {
        return Conversation::query()
            ->where('user_id', $this->user_id)
            ->where('type', 'cronbot')
            ->where(function ($query) {
                $query->where('path_state->cronbot_id', $this->id);
                if ($this->name) {
                    $query->orWhere('title', $this->name);
                }
            })
            ->orderByDesc('created_at');
    }

    /**
     * Check if the task is due to run based on its schedule and `next_run_at`.
     *
     * @return bool
     */
    public function isDue()
    {
        return $this->is_active && now()->greaterThanOrEqualTo($this->next_run_at);
    }

    /**
     * Deactivate the task.
     */
    public function deactivate()
    {
        $this->update(['is_active' => false]);
    }

    /**
     * Schedule the next run for a repeating task.
     */
    public function scheduleNextRun()
    {
        if (!$this->is_repeating || !$this->schedule) {
            return;
        }

        // Example using a cron parser library (e.g., dragonmantank/cron-expression)
        $cron = \Cron\CronExpression::factory($this->schedule);
        $this->next_run_at = $cron->getNextRunDate()->format('Y-m-d H:i:s');
        $this->save();
    }

    /**
     * If a repeating cron expression is in the past, move next_run_at to the next future slot.
     */
    public function catchUpNextRun(): bool
    {
        if (!$this->is_repeating || !$this->schedule) {
            return false;
        }

        try {
            $cron = \Cron\CronExpression::factory($this->schedule);
            $next = $cron->getNextRunDate();
        } catch (\Throwable $e) {
            return false;
        }

        if (!$this->next_run_at || $this->next_run_at->isPast()) {
            $this->next_run_at = $next;
            $this->save();
            return true;
        }

        return false;
    }
}
