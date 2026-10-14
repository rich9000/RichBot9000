<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Contact;
use App\Models\Meeting;
use App\Models\MeetingAgendaItem;
use App\Models\MeetingMember;
use App\Models\MeetingSlide;
use App\Models\User;
use App\Services\Tools\CatalogAccess;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class MeetingService
{
    public function create(User $user, array $data): Meeting
    {
        $meeting = Meeting::create([
            'user_id' => $user->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'starts_at' => Meeting::parseInstant($data['starts_at'] ?? null),
            'duration_minutes' => (int) ($data['duration_minutes'] ?? 60),
            'status' => 'scheduled',
            'presenter_user_id' => $data['presenter_user_id'] ?? $user->id,
            'takeaway_assistant_id' => $data['takeaway_assistant_id']
                ?? Assistant::query()->where('name', 'Meeting Takeaway')->value('id'),
            'takeaway_preset' => $data['takeaway_preset'] ?? 'standup',
            'takeaway_prompt' => $data['takeaway_prompt'] ?? null,
            'after_assistant_id' => $data['after_assistant_id'] ?? null,
            'after_prompt' => $data['after_prompt'] ?? null,
        ]);

        $this->addMember($meeting, [
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => 'presenter',
        ], false);

        return $meeting->fresh();
    }

    public function addMember(Meeting $meeting, array $data, bool $invite = false): MeetingMember
    {
        $email = $data['email'] ?? null;
        $userId = $data['user_id'] ?? null;
        if (! empty($data['contact_id']) && ! $email) {
            $contact = Contact::find($data['contact_id']);
            $email = $contact?->email;
            $data['name'] = $data['name'] ?? $contact?->name;
        }
        $match = null;
        if ($userId || $email) {
            $match = MeetingMember::query()
                ->where('meeting_id', $meeting->id)
                ->where(function ($q) use ($userId, $email) {
                    if ($userId) {
                        $q->orWhere('user_id', $userId);
                    }
                    if ($email) {
                        $q->orWhere('email', $email);
                    }
                })
                ->first();
        }
        if ($match) {
            if ($invite) {
                $this->sendInvite($meeting, $match);
            }

            return $match;
        }

        $member = MeetingMember::create([
            'meeting_id' => $meeting->id,
            'user_id' => $userId,
            'contact_id' => $data['contact_id'] ?? null,
            'name' => $data['name'] ?? null,
            'email' => $email,
            'role' => $data['role'] ?? 'attendee',
            'invite_token' => Str::random(48),
            'rsvp' => 'pending',
        ]);

        if ($invite) {
            $this->sendInvite($meeting, $member);
        }

        return $member;
    }

    public function sendInvite(Meeting $meeting, MeetingMember $member): bool
    {
        $email = $member->email ?: $member->user?->email ?: $member->contact?->email;
        if (! $email) {
            return false;
        }
        $url = rtrim((string) config('app.url'), '/').'/app/m/'.$member->invite_token;
        Mail::send('emails.meeting-invite', [
            'title' => $meeting->title,
            'description' => $meeting->description,
            'startsAt' => $meeting->chicagoLabel('starts_at'),
            'durationMinutes' => $meeting->duration_minutes,
            'memberName' => $member->displayName(),
            'url' => $url,
        ], function ($message) use ($email, $meeting) {
            $message->to($email)->subject($meeting->title.' — meeting invite');
        });
        $member->invited_at = now();
        $member->save();

        return true;
    }

    public function canManage(?User $user, Meeting $meeting): bool
    {
        if (! $user) {
            return false;
        }
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return true;
        }

        return (int) $meeting->user_id === (int) $user->id
            || (int) $meeting->presenter_user_id === (int) $user->id;
    }

    public function canView(?User $user, Meeting $meeting): bool
    {
        if ($this->canManage($user, $meeting)) {
            return true;
        }
        if (! $user) {
            return false;
        }

        return $meeting->members()->where('user_id', $user->id)->exists();
    }

    public function validatedAssistantId(?User $user, $id): ?int
    {
        if (! $id || ! $user) {
            return null;
        }
        $assistant = Assistant::find($id);
        if (! $assistant || ! CatalogAccess::mayUseAssistant($user, $assistant)) {
            return null;
        }

        return (int) $assistant->id;
    }

    public function present(Meeting $meeting, bool $owner = true): array
    {
        $meeting->loadMissing([
            'owner:id,name,email',
            'presenter:id,name,email',
            'takeawayAssistant:id,name',
            'afterAssistant:id,name',
            'members.user:id,name,email',
            'agendaItems.slides',
            'agendaItems.project:id,name,description',
            'agendaItems.task:id,title,description,status,user_id,project_id',
            'agendaItems.task.users:id,name',
            'agendaItems.task.creator:id,name',
            'actionItems.assigneeUser:id,name',
            'recordings.user:id,name',
            'recordings.member',
        ]);

        $agenda = $meeting->agendaItems->map(fn (MeetingAgendaItem $item) => $this->presentAgendaItem($item))->values()->all();
        $currentSlide = $meeting->currentSlide;
        if (! $currentSlide && $meeting->current_slide_id) {
            $currentSlide = MeetingSlide::find($meeting->current_slide_id);
        }
        if ($currentSlide && $meeting->current_agenda_item_id
            && (int) $currentSlide->meeting_agenda_item_id !== (int) $meeting->current_agenda_item_id) {
            $currentSlide = null;
        }

        $payload = [
            'id' => $meeting->id,
            'title' => $meeting->title,
            'description' => $meeting->description,
            'starts_at' => optional($meeting->starts_at)->toIso8601String(),
            'duration_minutes' => (int) $meeting->duration_minutes,
            'status' => $meeting->status,
            'presenter' => [
                'id' => $meeting->presenter_user_id,
                'name' => $meeting->presenter?->name ?: $meeting->owner?->name,
            ],
            'current_agenda_item_id' => $meeting->current_agenda_item_id,
            'current_slide_id' => $meeting->current_slide_id,
            'current_slide' => $currentSlide ? $this->presentSlide($currentSlide) : null,
            'agenda' => $agenda,
            'started_at' => optional($meeting->started_at)->toIso8601String(),
            'ended_at' => optional($meeting->ended_at)->toIso8601String(),
            'can_manage' => $owner,
            'can_present' => $owner,
            'takeaway_preset' => $meeting->takeaway_preset,
            'minutes' => $meeting->minutes,
            'members' => $meeting->members->map(fn (MeetingMember $m) => $this->presentMember($meeting, $m, $owner))->values()->all(),
            'action_items' => $meeting->actionItems->map(fn ($row) => $this->presentActionItem($row))->values()->all(),
            'recordings' => $meeting->recordings->map(fn ($row) => $this->presentRecording($row))->values()->all(),
        ];

        if ($owner) {
            $payload['user_id'] = $meeting->user_id;
            $payload['takeaway_assistant'] = $meeting->takeawayAssistant
                ? ['id' => $meeting->takeawayAssistant->id, 'name' => $meeting->takeawayAssistant->name]
                : null;
            $payload['takeaway_prompt'] = $meeting->takeaway_prompt;
            $payload['takeaway_run_at'] = optional($meeting->takeaway_run_at)->toIso8601String();
            $payload['takeaway_conversation_id'] = $meeting->takeaway_conversation_id;
            $payload['takeaway_error'] = $meeting->takeaway_error;
            $payload['after_assistant'] = $meeting->afterAssistant
                ? ['id' => $meeting->afterAssistant->id, 'name' => $meeting->afterAssistant->name]
                : null;
            $payload['after_prompt'] = $meeting->after_prompt;
            $afterPlaybook = $meeting->relationLoaded('afterPlaybook') ? $meeting->afterPlaybook : $meeting->afterPlaybook()->first();
            $payload['after_playbook'] = $afterPlaybook ? [
                'id' => $afterPlaybook->id,
                'name' => $afterPlaybook->name,
                'slug' => $afterPlaybook->slug,
            ] : null;
            $payload['after_conversation_id'] = $meeting->after_conversation_id;
            $payload['after_error'] = $meeting->after_error;
            $payload['report_body'] = $meeting->report_body;
            $payload['report_sent_at'] = optional($meeting->report_sent_at)->toIso8601String();
            $ownerMember = $meeting->members->first(fn (MeetingMember $m) => (int) $m->user_id === (int) $meeting->user_id)
                ?: $meeting->members->first();
            $payload['guest_url'] = $ownerMember
                ? rtrim((string) config('app.url'), '/').'/app/m/'.$ownerMember->invite_token
                : null;
        }

        return $payload;
    }

    public function presentJoin(Meeting $meeting, MeetingMember $member): array
    {
        $data = $this->present($meeting, false);
        unset($data['minutes'], $data['action_items'], $data['recordings'], $data['takeaway_preset']);
        $data['members'] = $meeting->members->map(fn (MeetingMember $m) => [
            'id' => $m->id,
            'name' => $m->displayName(),
            'role' => $m->role,
        ])->values()->all();
        $data['member'] = [
            'id' => $member->id,
            'name' => $member->displayName(),
            'role' => $member->role,
        ];
        $data['can_present'] = $member->role === 'presenter' || (int) $member->user_id === (int) $meeting->presenter_user_id;
        $tracks = $meeting->recordings;
        $presenterTrack = $tracks->where('kind', 'presenter_audio')->sortByDesc('id')->first()
            ?: $tracks->sortByDesc('id')->first();
        $data['live_caption'] = $presenterTrack?->live_transcript;
        $data['recording_id'] = $tracks
            ->where('meeting_member_id', $member->id)
            ->whereIn('status', ['recording', 'pending'])
            ->sortByDesc('id')
            ->first()?->id;

        return $data;
    }

    public function presentAgendaItem(MeetingAgendaItem $item): array
    {
        $project = $item->project;
        $task = $item->task;

        return [
            'id' => $item->id,
            'title' => $item->title,
            'notes' => $item->notes,
            'order' => (int) $item->order,
            'duration_minutes' => $item->duration_minutes,
            'project_id' => $item->project_id,
            'task_id' => $item->task_id,
            'project' => $project ? [
                'id' => $project->id,
                'name' => $project->name,
                'description' => $project->description,
            ] : null,
            'task' => $task ? [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'status' => $task->status,
                'assignees' => $task->users?->pluck('name')->filter()->values()->all()
                    ?: array_values(array_filter([$task->creator?->name])),
            ] : null,
            'slides' => $item->slides->map(fn (MeetingSlide $slide) => $this->presentSlide($slide))->values()->all(),
        ];
    }

    public function presentSlide(MeetingSlide $slide): array
    {
        return [
            'id' => $slide->id,
            'agenda_item_id' => $slide->meeting_agenda_item_id,
            'order' => (int) $slide->order,
            'kind' => $slide->kind,
            'title' => $slide->title,
            'body' => $slide->body,
            'image_url' => $slide->image_url,
        ];
    }

    public function presentMember(Meeting $meeting, MeetingMember $member, bool $owner): array
    {
        $row = [
            'id' => $member->id,
            'name' => $member->displayName(),
            'role' => $member->role,
            'rsvp' => $member->rsvp,
            'joined_at' => optional($member->joined_at)->toIso8601String(),
            'user_id' => $member->user_id,
        ];
        if ($owner) {
            $row['email'] = $member->email ?: $member->user?->email;
            $row['invite_url'] = rtrim((string) config('app.url'), '/').'/app/m/'.$member->invite_token;
            $row['invited_at'] = optional($member->invited_at)->toIso8601String();
            $row['last_seen_at'] = optional($member->last_seen_at)->toIso8601String();
        }

        return $row;
    }

    public function presentActionItem($row): array
    {
        return [
            'id' => $row->id,
            'title' => $row->title,
            'details' => $row->details,
            'assignee_name' => $row->assignee_name ?: $row->assigneeUser?->name,
            'assignee_email' => $row->assignee_email,
            'assignee_user_id' => $row->assignee_user_id,
            'due_on' => optional($row->due_on)?->toDateString(),
            'status' => $row->status,
            'task_id' => $row->task_id,
        ];
    }

    public function presentRecording($row): array
    {
        return [
            'id' => $row->id,
            'user_id' => $row->user_id,
            'meeting_member_id' => $row->meeting_member_id,
            'recorder' => $row->user?->name ?: $row->member?->displayName(),
            'kind' => $row->kind,
            'status' => $row->status,
            'duration' => $row->duration,
            'transcription' => $row->transcription,
            'live_transcript' => $row->live_transcript,
            'started_at' => optional($row->started_at)->toIso8601String(),
        ];
    }

    public function firstCursor(Meeting $meeting): array
    {
        $item = $meeting->agendaItems()->with('slides')->first();
        $slide = $item?->slides->first();

        return [
            'agenda_item_id' => $item?->id,
            'slide_id' => $slide?->id,
        ];
    }

    public function queueProcess(Meeting $meeting): void
    {
        $cmd = escapeshellarg(PHP_BINARY)
            .' '.escapeshellarg(base_path('artisan'))
            .' meetings:process '.(int) $meeting->id
            .' > /dev/null 2>&1 &';
        exec($cmd);
    }
}
