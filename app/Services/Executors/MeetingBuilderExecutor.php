<?php

namespace App\Services\Executors;

use App\Models\Meeting;
use App\Services\MeetingService;
use Exception;
use Illuminate\Support\Facades\Validator;

class MeetingBuilderExecutor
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

    public function meeting_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $rows = $this->visibleQuery()->orderByDesc('starts_at')->get()->map(fn (Meeting $row) => [
            'id' => $row->id,
            'title' => $row->title,
            'starts_at' => optional($row->starts_at)->toIso8601String(),
            'duration_minutes' => $row->duration_minutes,
            'status' => $row->status,
            'bucket' => $row->listBucket(),
        ]);

        return ['success' => true, 'data' => $rows];
    }

    public function meeting_get($arguments)
    {
        $row = $this->findOwned($arguments['meeting_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }

        return ['success' => true, 'data' => app(MeetingService::class)->present($row)];
    }

    public function meeting_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'starts_at' => 'required|date',
            'duration_minutes' => 'nullable|integer',
            'takeaway_preset' => 'nullable|string|in:standup,retro,client,hiring,custom',
            'takeaway_prompt' => 'nullable|string',
            'after_assistant_id' => 'nullable|integer',
            'after_prompt' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $arguments['after_assistant_id'] = app(MeetingService::class)->validatedAssistantId($this->user, $arguments['after_assistant_id'] ?? null);
            $row = app(MeetingService::class)->create($this->user, $arguments);

            return ['success' => true, 'data' => app(MeetingService::class)->present($row)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function meeting_update($arguments)
    {
        $row = $this->findOwned($arguments['meeting_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $payload = [];
        foreach (['title', 'description', 'starts_at', 'duration_minutes', 'takeaway_preset', 'takeaway_prompt', 'after_prompt'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field];
            }
        }
        if (array_key_exists('after_assistant_id', $arguments)) {
            $payload['after_assistant_id'] = app(MeetingService::class)->validatedAssistantId($this->user, $arguments['after_assistant_id']);
        }
        if (array_key_exists('starts_at', $payload)) {
            $payload['starts_at'] = Meeting::parseInstant($payload['starts_at'], $arguments['timezone'] ?? null);
        }
        if ($payload) {
            $row->update($payload);
        }

        return ['success' => true, 'data' => app(MeetingService::class)->present($row->fresh())];
    }

    public function meeting_member_add($arguments)
    {
        $row = $this->findOwned($arguments['meeting_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $validator = Validator::make($arguments, [
            'email' => 'required|email',
            'name' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $member = app(MeetingService::class)->addMember($row, [
            'email' => $arguments['email'],
            'name' => $arguments['name'] ?? null,
        ], true);

        return ['success' => true, 'data' => app(MeetingService::class)->presentMember($row, $member, true)];
    }

    public function meeting_agenda_add($arguments)
    {
        $row = $this->findOwned($arguments['meeting_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $validator = Validator::make($arguments, [
            'title' => 'required|string|max:255',
            'notes' => 'nullable|string',
            'project_id' => 'nullable|integer',
            'task_id' => 'nullable|integer',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $item = $row->agendaItems()->create([
            'title' => $arguments['title'],
            'notes' => $arguments['notes'] ?? null,
            'project_id' => $arguments['project_id'] ?? null,
            'task_id' => $arguments['task_id'] ?? null,
            'order' => ((int) $row->agendaItems()->max('order')) + 1,
        ]);

        return ['success' => true, 'data' => app(MeetingService::class)->presentAgendaItem($item->fresh(['slides', 'project', 'task']))];
    }

    public function meeting_invite($arguments)
    {
        $row = $this->findOwned($arguments['meeting_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Meeting not found'];
        }
        $sent = 0;
        foreach ($row->members as $member) {
            if (app(MeetingService::class)->sendInvite($row, $member)) {
                $sent++;
            }
        }

        return ['success' => true, 'data' => ['sent' => $sent]];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'meeting_list',
                'description' => 'List this user\'s meetings',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'meeting_get',
                'description' => 'Get one meeting with agenda and members',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                ],
            ],
            [
                'name' => 'meeting_create',
                'description' => 'Create a meeting. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true, 'description' => 'Title'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Notes'],
                    ['name' => 'starts_at', 'type' => 'string', 'required' => true, 'description' => 'Start datetime ISO-8601'],
                    ['name' => 'duration_minutes', 'type' => 'integer', 'required' => false, 'description' => 'Length in minutes'],
                    ['name' => 'takeaway_preset', 'type' => 'string', 'required' => false, 'description' => 'standup, retro, client, hiring, or custom'],
                    ['name' => 'takeaway_prompt', 'type' => 'string', 'required' => false, 'description' => 'Extra takeaway instructions'],
                    ['name' => 'after_assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Optional extra assistant to run after the takeaway'],
                    ['name' => 'after_prompt', 'type' => 'string', 'required' => false, 'description' => 'Instructions for that extra assistant'],
                ],
            ],
            [
                'name' => 'meeting_update',
                'description' => 'Update a meeting this user owns',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                    ['name' => 'title', 'type' => 'string', 'required' => false, 'description' => 'Title'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'Notes'],
                    ['name' => 'starts_at', 'type' => 'string', 'required' => false, 'description' => 'Start datetime'],
                    ['name' => 'duration_minutes', 'type' => 'integer', 'required' => false, 'description' => 'Length in minutes'],
                    ['name' => 'takeaway_preset', 'type' => 'string', 'required' => false, 'description' => 'standup, retro, client, hiring, or custom'],
                    ['name' => 'takeaway_prompt', 'type' => 'string', 'required' => false, 'description' => 'Extra takeaway instructions'],
                    ['name' => 'after_assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Optional extra assistant after the takeaway'],
                    ['name' => 'after_prompt', 'type' => 'string', 'required' => false, 'description' => 'Instructions for that extra assistant'],
                ],
            ],
            [
                'name' => 'meeting_member_add',
                'description' => 'Invite someone to a meeting by email',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                    ['name' => 'email', 'type' => 'string', 'required' => true, 'description' => 'Invite email'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'Display name'],
                ],
            ],
            [
                'name' => 'meeting_agenda_add',
                'description' => 'Add an agenda item to a meeting',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                    ['name' => 'title', 'type' => 'string', 'required' => true, 'description' => 'Agenda title'],
                    ['name' => 'notes', 'type' => 'string', 'required' => false, 'description' => 'Notes'],
                    ['name' => 'project_id', 'type' => 'integer', 'required' => false, 'description' => 'Linked project id'],
                    ['name' => 'task_id', 'type' => 'integer', 'required' => false, 'description' => 'Linked task id'],
                ],
            ],
            [
                'name' => 'meeting_invite',
                'description' => 'Send or resend invite emails for a meeting',
                'strict' => true,
                'parameters' => [
                    ['name' => 'meeting_id', 'type' => 'integer', 'required' => true, 'description' => 'Meeting id'],
                ],
            ],
        ];
    }

    private function visibleQuery()
    {
        $query = Meeting::query();
        if ($this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin()) {
            return $query;
        }
        $userId = $this->user->id;

        return $query->where(function ($q) use ($userId) {
            $q->where('user_id', $userId)
                ->orWhere('presenter_user_id', $userId)
                ->orWhereHas('members', fn ($m) => $m->where('user_id', $userId));
        });
    }

    private function findOwned($id): ?Meeting
    {
        if (! $id || ! $this->user) {
            return null;
        }
        $row = Meeting::find($id);
        if (! $row || ! app(MeetingService::class)->canManage($this->user, $row)) {
            return null;
        }

        return $row;
    }
}
