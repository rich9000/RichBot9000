<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\MeetingActionItem;
use App\Models\MeetingMember;
use App\Models\MeetingRecording;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MeetingCompletionService
{
    public function runDue(): int
    {
        $ran = 0;
        Meeting::query()
            ->where('status', 'ended')
            ->whereNull('takeaway_run_at')
            ->orderBy('id')
            ->get()
            ->each(function (Meeting $meeting) use (&$ran) {
                if ($this->process($meeting)) {
                    $ran++;
                }
            });

        return $ran;
    }

    public function process(Meeting $meeting, bool $force = false, ?bool $email = null): bool
    {
        $recordings = $meeting->recordings()->get();
        $media = app(MeetingRecordingService::class);
        foreach ($recordings as $recording) {
            if (! in_array($recording->status, ['ready'], true) || $force) {
                try {
                    $media->transcribe($recording);
                } catch (\Throwable $e) {
                    Log::error('Meeting recording process failed', ['id' => $recording->id, 'error' => $e->getMessage()]);
                }
            }
        }

        $this->runTakeaway($meeting, $force);
        $meeting = $meeting->fresh();
        $shouldEmail = $email ?? ! $meeting->report_sent_at;
        if ($shouldEmail) {
            $this->emailReport($meeting);
        }
        $this->runAfterAssistant($meeting->fresh(), $force);

        return true;
    }

    public function runTakeaway(Meeting $meeting, bool $force = false): ?Conversation
    {
        $assistant = $meeting->resolvedTakeawayAssistant();
        if (! $assistant) {
            $meeting->takeaway_error = 'Meeting Takeaway assistant is missing.';
            $meeting->save();

            return null;
        }
        $reserved = false;
        DB::transaction(function () use ($meeting, $force, &$reserved) {
            $locked = Meeting::query()->whereKey($meeting->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            if (! $force && $locked->takeaway_run_at) {
                return;
            }
            $locked->takeaway_run_at = now();
            $locked->takeaway_error = null;
            $locked->save();
            $reserved = true;
            $meeting->setRawAttributes($locked->getAttributes());
            $meeting->syncOriginal();
        });
        if (! $reserved) {
            return null;
        }
        try {
            $user = $meeting->owner ?: User::find($meeting->user_id);
            $prompt = $this->takeawayUserMessage($meeting);
            $conversation = Conversation::create([
                'title' => 'Meeting takeaway · '.$meeting->title.' #'.$meeting->id,
                'user_id' => $user?->id,
                'type' => 'meeting_takeaway',
                'status' => 'active',
                'assistant_id' => $assistant->id,
                'model_id' => $assistant->model_id,
                'system_message' => config('meeting_takeaway.system_message'),
                'prompt' => $prompt,
                'path_state' => [
                    'meeting_takeaway' => ['meeting_id' => $meeting->id],
                ],
            ]);
            $conversation->addMessage('system', config('meeting_takeaway.system_message'));
            $conversation->addMessage('user', $prompt);
            app(AssistantChatService::class)->runTurn($conversation, $assistant, $user);
            $meeting->takeaway_conversation_id = $conversation->id;
            $meeting->takeaway_error = null;
            $meeting->save();

            return $conversation->fresh();
        } catch (\Throwable $e) {
            Log::error('Meeting takeaway failed', ['meeting_id' => $meeting->id, 'error' => $e->getMessage()]);
            $meeting->takeaway_error = $e->getMessage();
            $meeting->save();

            return null;
        }
    }

    public function takeawayUserMessage(Meeting $meeting): string
    {
        $preset = (string) $meeting->takeaway_preset;
        $addendum = (string) (config('meeting_takeaway.presets.'.$preset.'.prompt') ?? '');
        $extra = trim((string) $meeting->takeaway_prompt);
        $parts = array_filter([
            'Write the takeaway for this meeting using your tools.',
            $addendum,
            $extra,
            "Meeting data:\n".json_encode($this->payload($meeting), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ]);

        return implode("\n\n", $parts);
    }

    public function payload(Meeting $meeting): array
    {
        $meeting->loadMissing([
            'owner:id,name,email',
            'presenter:id,name',
            'members.user:id,name,email',
            'agendaItems.project:id,name,description',
            'agendaItems.task:id,title,description,status,user_id',
            'agendaItems.task.users:id,name',
            'agendaItems.task.creator:id,name',
            'actionItems',
            'recordings.user:id,name',
            'recordings.member',
            'events',
        ]);

        return [
            'meeting' => [
                'id' => $meeting->id,
                'title' => $meeting->title,
                'description' => $meeting->description,
                'starts_at' => optional($meeting->starts_at)->toIso8601String(),
                'duration_minutes' => $meeting->duration_minutes,
                'presenter' => $meeting->presenter?->name ?: $meeting->owner?->name,
            ],
            'attendees' => $meeting->members->map(function (MeetingMember $m) {
                return [
                    'id' => $m->id,
                    'name' => $m->displayName(),
                    'email' => $m->email ?: $m->user?->email,
                    'role' => $m->role,
                    'joined' => (bool) $m->joined_at,
                ];
            })->values()->all(),
            'agenda' => $meeting->agendaItems->map(fn ($item) => [
                'id' => $item->id,
                'title' => $item->title,
                'notes' => $item->notes,
                'project' => $item->project?->only(['id', 'name', 'description']),
                'task' => $item->task ? array_merge($item->task->only(['id', 'title', 'description', 'status']), [
                    'assignees' => $item->task->users?->pluck('name')->filter()->values()->all() ?: array_filter([$item->task->creator?->name]),
                ]) : null,
            ])->values()->all(),
            'timeline' => $meeting->events->map(fn ($e) => [
                'at' => optional($e->at)->toIso8601String(),
                'agenda_item_id' => $e->agenda_item_id,
                'slide_id' => $e->slide_id,
            ])->values()->all(),
            'transcripts' => $meeting->recordings->map(function (MeetingRecording $row) {
                return [
                    'id' => $row->id,
                    'user_id' => $row->user_id,
                    'meeting_member_id' => $row->meeting_member_id,
                    'recorder' => $row->user?->name ?: $row->member?->displayName(),
                    'kind' => $row->kind,
                    'transcription' => $row->transcription,
                    'live_transcript' => $row->live_transcript,
                ];
            })->values()->all(),
            'minutes' => $meeting->minutes,
            'action_items' => $meeting->actionItems->map(fn (MeetingActionItem $row) => [
                'id' => $row->id,
                'title' => $row->title,
                'details' => $row->details,
                'assignee' => $row->assignee_name,
                'due_on' => optional($row->due_on)?->toDateString(),
            ])->values()->all(),
        ];
    }

    public function assembleReport(Meeting $meeting): string
    {
        $data = $this->payload($meeting->fresh());
        $starts = $data['meeting']['starts_at'] ?? '';
        $lines = [
            $data['meeting']['title'],
            'When: '.$starts.($data['meeting']['duration_minutes'] ? ' · '.$data['meeting']['duration_minutes'].' minutes' : ''),
            'Presenter: '.($data['meeting']['presenter'] ?? ''),
            '',
            'Attendees:',
        ];
        foreach ($data['attendees'] as $row) {
            $lines[] = '- '.$row['name'].($row['joined'] ? ' (joined)' : ' (invited)');
        }
        $lines[] = '';
        $lines[] = 'Agenda:';
        foreach ($data['agenda'] as $item) {
            $extra = [];
            if (! empty($item['project']['name'])) {
                $extra[] = 'project '.$item['project']['name'];
            }
            if (! empty($item['task']['title'])) {
                $extra[] = 'task '.$item['task']['title'].' ('.$item['task']['status'].')';
            }
            $lines[] = '- '.$item['title'].($extra ? ' — '.implode(', ', $extra) : '');
        }
        $lines[] = '';
        $lines[] = 'Minutes:';
        $lines[] = $meeting->minutes ?: '(none yet)';
        if ($meeting->actionItems->isNotEmpty()) {
            $lines[] = '';
            $lines[] = 'Action items:';
            foreach ($meeting->actionItems as $item) {
                $lines[] = '- '.$item->title
                    .' — '.($item->assignee_name ?: $item->assigneeUser?->name ?: 'unassigned')
                    .' — '.(optional($item->due_on)?->toDateString() ?: 'no date');
            }
        }
        $transcripts = array_filter($data['transcripts'], fn ($row) => trim((string) ($row['transcription'] ?: $row['live_transcript'] ?: '')) !== '');
        if ($transcripts) {
            $lines[] = '';
            $lines[] = 'Transcripts:';
            foreach ($transcripts as $row) {
                $lines[] = '— '.($row['recorder'] ?: 'Recorder').' ('.$row['kind'].')';
                $lines[] = trim((string) ($row['transcription'] ?: $row['live_transcript']));
                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }

    public function emailReport(Meeting $meeting): void
    {
        $meeting->loadMissing([
            'members.user',
            'actionItems.assigneeUser',
            'agendaItems.project:id,name',
            'agendaItems.task:id,title,status',
            'recordings.user:id,name',
            'recordings.member',
            'presenter:id,name',
            'owner:id,name',
        ]);
        $meeting->report_body = $this->assembleReport($meeting);
        $meeting->save();
        $attendees = $meeting->members->map(fn (MeetingMember $m) => [
            'name' => $m->displayName(),
            'joined' => (bool) $m->joined_at,
        ])->all();
        $actionItems = $meeting->actionItems->map(fn (MeetingActionItem $item) => [
            'title' => $item->title,
            'owner' => $item->assignee_name ?: $item->assigneeUser?->name ?: '—',
            'due' => optional($item->due_on)?->toDateString() ?: '—',
        ])->all();
        $agenda = $meeting->agendaItems->map(function ($item) {
            $bits = [];
            if ($item->project?->name) {
                $bits[] = 'Project: '.$item->project->name;
            }
            if ($item->task?->title) {
                $bits[] = 'Task: '.$item->task->title.' ('.$item->task->status.')';
            }

            return [
                'title' => $item->title,
                'extra' => implode(' · ', $bits),
            ];
        })->all();
        $transcripts = $meeting->recordings->map(fn (MeetingRecording $row) => [
            'recorder' => $row->user?->name ?: $row->member?->displayName() ?: 'Recorder',
            'kind' => $row->kind,
            'text' => $row->transcription ?: $row->live_transcript,
        ])->all();
        $sent = 0;
        foreach ($meeting->members as $member) {
            $email = $member->email ?: $member->user?->email;
            if (! $email) {
                continue;
            }
            try {
                Mail::send('emails.meeting-report', [
                    'title' => $meeting->title,
                    'startsAt' => $meeting->chicagoLabel('starts_at'),
                    'durationMinutes' => $meeting->duration_minutes,
                    'presenter' => $meeting->presenter?->name ?: $meeting->owner?->name,
                    'attendees' => $attendees,
                    'agenda' => $agenda,
                    'minutes' => $meeting->minutes,
                    'actionItems' => $actionItems,
                    'transcripts' => $transcripts,
                    'url' => rtrim((string) config('app.url'), '/').'/app/meetings/'.$meeting->id,
                ], function ($message) use ($email, $meeting) {
                    $message->to($email)->subject($meeting->title.' — meeting takeaway');
                });
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Meeting report email failed', ['email' => $email, 'error' => $e->getMessage()]);
            }
        }
        if ($sent) {
            $meeting->report_sent_at = now();
            $meeting->save();
        }
    }

    public function runAfterAssistant(Meeting $meeting, bool $force = false): ?Conversation
    {
        if (! $meeting->after_assistant_id) {
            return null;
        }
        if (! $force && $meeting->after_run_at) {
            return null;
        }
        $assistant = Assistant::find($meeting->after_assistant_id);
        if (! $assistant) {
            return null;
        }
        $user = $meeting->owner ?: User::find($meeting->user_id);
        $prompt = trim((string) $meeting->after_prompt);
        if ($prompt === '') {
            $prompt = 'This meeting just finished. Review the takeaway and act with your tools.';
        }
        $data = $this->payload($meeting);
        $playbook = $meeting->after_playbook_id ? $meeting->afterPlaybook : null;
        if ($playbook && $user) {
            $result = app(AiJobService::class)->runPlaybook($user, [
                'playbook' => $playbook->slug,
                'goal' => $prompt,
                'facts' => $data,
                'assistant_id' => $assistant->id,
            ], null, ['kind' => 'meeting', 'id' => $meeting->id]);
            if (! ($result['success'] ?? false)) {
                $meeting->after_error = $result['error'] ?? 'Playbook did not start.';
                $meeting->save();

                return null;
            }
            $conversation = Conversation::find($result['data']['conversation_id'] ?? 0);
            if (! $conversation) {
                $meeting->after_error = 'Playbook did not open a conversation.';
                $meeting->save();

                return null;
            }
            $meeting->after_run_at = now();
            $meeting->after_conversation_id = $conversation->id;
            $meeting->after_error = null;
            $meeting->save();

            return $conversation;
        }
        $userMessage = $prompt."\n\n".json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        try {
            $conversation = Conversation::create([
                'title' => 'Meeting follow-up · '.$meeting->title.' #'.$meeting->id,
                'user_id' => $user?->id,
                'type' => 'meeting_complete',
                'status' => 'active',
                'assistant_id' => $assistant->id,
                'model_id' => $assistant->model_id,
                'system_message' => $assistant->system_message,
                'prompt' => $prompt,
                'path_state' => ['meeting_complete' => ['meeting_id' => $meeting->id]],
            ]);
            if ($assistant->system_message) {
                $conversation->addMessage('system', $assistant->system_message);
            }
            $conversation->addMessage('user', $userMessage);
            app(AssistantChatService::class)->runTurn($conversation, $assistant, $user);
            $meeting->after_run_at = now();
            $meeting->after_conversation_id = $conversation->id;
            $meeting->after_error = null;
            $meeting->save();

            return $conversation->fresh();
        } catch (\Throwable $e) {
            $meeting->after_error = $e->getMessage();
            $meeting->save();

            return null;
        }
    }
}
