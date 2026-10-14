<?php

namespace App\Services\Executors;

use App\Models\Meeting;
use App\Models\MeetingActionItem;
use App\Models\Task;
use App\Services\MeetingCompletionService;
use App\Services\MeetingService;
use Illuminate\Support\Facades\Validator;

class MeetingTakeawayExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function meeting_takeaway_get($arguments)
    {
        $meeting = $this->meeting($arguments);
        if (! $meeting) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }

        return ['success' => true, 'data' => app(MeetingCompletionService::class)->payload($meeting)];
    }

    public function meeting_minutes_set($arguments)
    {
        $meeting = $this->meeting($arguments);
        if (! $meeting) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $validator = Validator::make($arguments, [
            'minutes' => 'required|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $meeting->minutes = $arguments['minutes'];
        $meeting->save();

        return ['success' => true, 'data' => ['minutes' => $meeting->minutes]];
    }

    public function meeting_action_item_create($arguments)
    {
        $meeting = $this->meeting($arguments);
        if (! $meeting) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $validator = Validator::make($arguments, [
            'title' => 'required|string|max:255',
            'details' => 'nullable|string',
            'assignee_user_id' => 'nullable|integer',
            'assignee_email' => 'nullable|email',
            'due_on' => 'nullable|date',
            'create_task' => 'nullable|boolean',
            'project_id' => 'nullable|integer',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $member = null;
        if (! empty($arguments['assignee_email'])) {
            $member = $meeting->members()->where('email', $arguments['assignee_email'])->first();
        }
        $taskId = null;
        if (! empty($arguments['create_task']) && ! empty($arguments['project_id'])) {
            $order = ((int) Task::query()->where('project_id', $arguments['project_id'])->max('order')) + 1;
            $task = Task::create([
                'title' => $arguments['title'],
                'description' => $arguments['details'] ?? null,
                'user_id' => $this->user?->id ?: $meeting->user_id,
                'project_id' => $arguments['project_id'],
                'status' => 'open',
                'order' => $order,
            ]);
            $taskId = $task->id;
        }
        $item = MeetingActionItem::create([
            'meeting_id' => $meeting->id,
            'title' => $arguments['title'],
            'details' => $arguments['details'] ?? null,
            'assignee_user_id' => $arguments['assignee_user_id'] ?? $member?->user_id,
            'assignee_member_id' => $member?->id,
            'assignee_name' => $member?->displayName() ?: ($arguments['assignee_email'] ?? null),
            'assignee_email' => $arguments['assignee_email'] ?? $member?->email,
            'due_on' => $arguments['due_on'] ?? null,
            'task_id' => $taskId,
            'order' => ((int) $meeting->actionItems()->max('order')) + 1,
        ]);

        return ['success' => true, 'data' => app(MeetingService::class)->presentActionItem($item)];
    }

    public function meeting_action_item_update($arguments)
    {
        $meeting = $this->meeting($arguments);
        if (! $meeting) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $item = $meeting->actionItems()->find($arguments['action_item_id'] ?? null);
        if (! $item) {
            return ['success' => false, 'error' => 'Action item not found'];
        }
        $payload = [];
        foreach (['title', 'details', 'due_on', 'status', 'assignee_email', 'assignee_name'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        $item->update($payload);

        return ['success' => true, 'data' => app(MeetingService::class)->presentActionItem($item->fresh())];
    }

    public function meeting_action_item_delete($arguments)
    {
        $meeting = $this->meeting($arguments);
        if (! $meeting) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $item = $meeting->actionItems()->find($arguments['action_item_id'] ?? null);
        if (! $item) {
            return ['success' => false, 'error' => 'Action item not found'];
        }
        $id = $item->id;
        $item->delete();

        return ['success' => true, 'data' => ['id' => (int) $id]];
    }

    public function meeting_report_get($arguments)
    {
        $meeting = $this->meeting($arguments);
        if (! $meeting) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }

        return ['success' => true, 'data' => ['report' => app(MeetingCompletionService::class)->assembleReport($meeting)]];
    }

    public function meeting_report_finalize($arguments)
    {
        $meeting = $this->meeting($arguments);
        if (! $meeting) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $meeting->report_body = app(MeetingCompletionService::class)->assembleReport($meeting);
        $meeting->save();

        return ['success' => true, 'data' => ['report_body' => $meeting->report_body]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'meeting_takeaway_get',
                'description' => 'Get attendees, agenda, transcripts, minutes, and action items for this meeting',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                ],
            ],
            [
                'name' => 'meeting_minutes_set',
                'description' => 'Write the meeting minutes markdown',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                    ['name' => 'minutes', 'type' => 'string', 'required' => true, 'description' => 'Minutes markdown'],
                ],
            ],
            [
                'name' => 'meeting_action_item_create',
                'description' => 'Create an action item with owner and due date',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                    ['name' => 'title', 'type' => 'string', 'required' => true, 'description' => 'Action item'],
                    ['name' => 'details', 'type' => 'string', 'required' => false, 'description' => 'Details'],
                    ['name' => 'assignee_email', 'type' => 'string', 'required' => false, 'description' => 'Owner email'],
                    ['name' => 'assignee_user_id', 'type' => 'integer', 'required' => false, 'description' => 'Owner user id'],
                    ['name' => 'due_on', 'type' => 'string', 'required' => false, 'description' => 'Due date YYYY-MM-DD'],
                    ['name' => 'create_task', 'type' => 'boolean', 'required' => false, 'description' => 'Also create a project task'],
                    ['name' => 'project_id', 'type' => 'integer', 'required' => false, 'description' => 'Project for the task'],
                ],
            ],
            [
                'name' => 'meeting_action_item_update',
                'description' => 'Update an action item',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                    ['name' => 'action_item_id', 'type' => 'integer', 'required' => true, 'description' => 'Action item id'],
                    ['name' => 'title', 'type' => 'string', 'required' => false, 'description' => 'Title'],
                    ['name' => 'details', 'type' => 'string', 'required' => false, 'description' => 'Details'],
                    ['name' => 'due_on', 'type' => 'string', 'required' => false, 'description' => 'Due date'],
                    ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => 'open or done'],
                ],
            ],
            [
                'name' => 'meeting_action_item_delete',
                'description' => 'Delete an action item',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                    ['name' => 'action_item_id', 'type' => 'integer', 'required' => true, 'description' => 'Action item id'],
                ],
            ],
            [
                'name' => 'meeting_report_get',
                'description' => 'Preview the assembled takeaway report',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                ],
            ],
            [
                'name' => 'meeting_report_finalize',
                'description' => 'Freeze minutes and action items into the report body',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                ],
            ],
        ];
    }

    private function meeting(array $arguments): ?Meeting
    {
        $state = $this->conversation?->getPathStateByKey('meeting_takeaway');
        $id = $arguments['meeting_id'] ?? (is_array($state) ? ($state['meeting_id'] ?? null) : null);
        if (! $id) {
            return null;
        }
        $meeting = Meeting::find($id);
        if (! $meeting) {
            return null;
        }
        if ($this->user && ! app(MeetingService::class)->canManage($this->user, $meeting)) {
            return null;
        }

        return $meeting;
    }
}
