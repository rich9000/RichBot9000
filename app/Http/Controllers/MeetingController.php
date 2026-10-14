<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Meeting;
use App\Models\MeetingActionItem;
use App\Models\MeetingAgendaItem;
use App\Models\MeetingEvent;
use App\Models\MeetingMember;
use App\Models\MeetingSlide;
use App\Services\MeetingCompletionService;
use App\Services\MeetingRecordingService;
use App\Services\MeetingService;
use Illuminate\Http\Request;

class MeetingController extends Controller
{
    public function __construct(private MeetingService $meetings)
    {
    }

    public function presets()
    {
        $presets = collect(config('meeting_takeaway.presets', []))->map(function ($row, $key) {
            return [
                'id' => $key,
                'label' => $row['label'] ?? $key,
                'description' => $row['description'] ?? '',
            ];
        })->values()->all();

        return response()->json($presets);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = Meeting::query()->orderByDesc('starts_at');
        if (! ($user && method_exists($user, 'isAdmin') && $user->isAdmin())) {
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhere('presenter_user_id', $user->id)
                    ->orWhereHas('members', fn ($m) => $m->where('user_id', $user->id));
            });
        }

        return response()->json($query->get()->map(fn (Meeting $row) => [
            'id' => $row->id,
            'title' => $row->title,
            'starts_at' => optional($row->starts_at)->toIso8601String(),
            'duration_minutes' => $row->duration_minutes,
            'status' => $row->status,
            'bucket' => $row->listBucket(),
            'can_manage' => $this->meetings->canManage($user, $row),
        ])->values());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'starts_at' => 'required|date',
            'duration_minutes' => 'nullable|integer|min:5|max:720',
            'takeaway_preset' => 'nullable|string|in:standup,retro,client,hiring,custom',
            'takeaway_prompt' => 'nullable|string',
            'members' => 'nullable|array',
            'members.*.email' => 'nullable|email',
            'members.*.name' => 'nullable|string|max:255',
            'members.*.user_id' => 'nullable|integer',
        ]);
        $data['takeaway_assistant_id'] = $this->meetings->validatedAssistantId($request->user(), $request->input('takeaway_assistant_id'));
        $data['after_assistant_id'] = $this->meetings->validatedAssistantId($request->user(), $request->input('after_assistant_id'));
        $meeting = $this->meetings->create($request->user(), $data);
        foreach ($data['members'] ?? [] as $row) {
            if (empty($row['email']) && empty($row['user_id'])) {
                continue;
            }
            $this->meetings->addMember($meeting, $row, true);
        }

        return response()->json($this->meetings->present($meeting->fresh()), 201);
    }

    public function show(Request $request, Meeting $meeting)
    {
        if (! $this->meetings->canView($request->user(), $meeting)) {
            abort(403);
        }

        return response()->json($this->meetings->present($meeting, $this->meetings->canManage($request->user(), $meeting)));
    }

    public function update(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'starts_at' => 'sometimes|date',
            'duration_minutes' => 'sometimes|integer|min:5|max:720',
            'takeaway_preset' => 'nullable|string|in:standup,retro,client,hiring,custom',
            'takeaway_prompt' => 'nullable|string',
            'after_prompt' => 'nullable|string',
            'after_playbook_id' => 'nullable|integer|exists:ai_playbooks,id',
            'minutes' => 'nullable|string',
        ]);
        if ($request->exists('takeaway_assistant_id')) {
            $data['takeaway_assistant_id'] = $this->meetings->validatedAssistantId($request->user(), $request->input('takeaway_assistant_id'));
        }
        if ($request->exists('after_assistant_id')) {
            $data['after_assistant_id'] = $this->meetings->validatedAssistantId($request->user(), $request->input('after_assistant_id'));
        }
        if ($request->exists('after_playbook_id')) {
            $playbookId = $request->input('after_playbook_id');
            $data['after_playbook_id'] = ($playbookId === '' || $playbookId === null) ? null : (int) $playbookId;
        }
        if (array_key_exists('starts_at', $data)) {
            $data['starts_at'] = Meeting::parseInstant($data['starts_at'], $request->input('timezone'));
        }
        $meeting->update($data);

        return response()->json($this->meetings->present($meeting->fresh()));
    }

    public function destroy(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        $meeting->delete();

        return response()->json(null, 204);
    }

    public function addMember(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        $data = $request->validate([
            'email' => 'nullable|email',
            'name' => 'nullable|string|max:255',
            'user_id' => 'nullable|integer|exists:users,id',
            'contact_id' => 'nullable|integer|exists:contacts,id',
            'role' => 'nullable|in:presenter,attendee',
            'invite' => 'nullable|boolean',
        ]);
        if (! empty($data['contact_id']) && empty($data['email'])) {
            $contact = Contact::find($data['contact_id']);
            $data['email'] = $contact?->email;
            $data['name'] = $data['name'] ?: $contact?->name;
        }
        if (empty($data['email']) && empty($data['user_id'])) {
            return response()->json(['message' => 'Email, contact, or user is required.'], 422);
        }
        $member = $this->meetings->addMember($meeting, $data, $request->boolean('invite', true));

        return response()->json($this->meetings->presentMember($meeting, $member, true), 201);
    }

    public function inviteMember(Request $request, Meeting $meeting, MeetingMember $member)
    {
        $this->assertManage($request, $meeting);
        if ((int) $member->meeting_id !== (int) $meeting->id) {
            abort(404);
        }
        if (! $this->meetings->sendInvite($meeting, $member)) {
            return response()->json(['message' => 'This member has no email.'], 422);
        }

        return response()->json($this->meetings->presentMember($meeting, $member->fresh(), true));
    }

    public function destroyMember(Request $request, Meeting $meeting, MeetingMember $member)
    {
        $this->assertManage($request, $meeting);
        if ((int) $member->meeting_id !== (int) $meeting->id) {
            abort(404);
        }
        if ((int) $member->user_id === (int) $meeting->user_id) {
            return response()->json(['message' => 'The owner cannot be removed.'], 422);
        }
        $member->delete();

        return response()->json(null, 204);
    }

    public function storeAgenda(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'notes' => 'nullable|string',
            'duration_minutes' => 'nullable|integer|min:1',
            'project_id' => 'nullable|integer|exists:projects,id',
            'task_id' => 'nullable|integer|exists:tasks,id',
        ]);
        $data['meeting_id'] = $meeting->id;
        $data['order'] = ((int) $meeting->agendaItems()->max('order')) + 1;
        $item = MeetingAgendaItem::create($data);

        return response()->json($this->meetings->presentAgendaItem($item->fresh(['slides', 'project', 'task.users', 'task.creator'])), 201);
    }

    public function updateAgenda(Request $request, Meeting $meeting, MeetingAgendaItem $item)
    {
        $this->assertManage($request, $meeting);
        $this->assertAgenda($meeting, $item);
        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'notes' => 'nullable|string',
            'duration_minutes' => 'nullable|integer|min:1',
            'project_id' => 'nullable|integer|exists:projects,id',
            'task_id' => 'nullable|integer|exists:tasks,id',
            'order' => 'nullable|integer',
        ]);
        $item->update($data);

        return response()->json($this->meetings->presentAgendaItem($item->fresh(['slides', 'project', 'task.users', 'task.creator'])));
    }

    public function destroyAgenda(Request $request, Meeting $meeting, MeetingAgendaItem $item)
    {
        $this->assertManage($request, $meeting);
        $this->assertAgenda($meeting, $item);
        $item->delete();

        return response()->json(null, 204);
    }

    public function storeSlide(Request $request, Meeting $meeting, MeetingAgendaItem $item)
    {
        $this->assertManage($request, $meeting);
        $this->assertAgenda($meeting, $item);
        $data = $request->validate([
            'kind' => 'required|in:markdown,image',
            'title' => 'nullable|string|max:255',
            'body' => 'nullable|string',
            'image' => 'nullable|image|max:8192',
        ]);
        $path = null;
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('meeting_slides/'.$meeting->id, 'public');
            $data['kind'] = 'image';
        }
        $slide = MeetingSlide::create([
            'meeting_agenda_item_id' => $item->id,
            'order' => ((int) $item->slides()->max('order')) + 1,
            'kind' => $data['kind'],
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
            'image_path' => $path,
        ]);

        return response()->json($this->meetings->presentSlide($slide), 201);
    }

    public function updateSlide(Request $request, Meeting $meeting, MeetingAgendaItem $item, MeetingSlide $slide)
    {
        $this->assertManage($request, $meeting);
        $this->assertAgenda($meeting, $item);
        if ((int) $slide->meeting_agenda_item_id !== (int) $item->id) {
            abort(404);
        }
        $data = $request->validate([
            'kind' => 'sometimes|in:markdown,image',
            'title' => 'nullable|string|max:255',
            'body' => 'nullable|string',
            'image' => 'nullable|image|max:8192',
        ]);
        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('meeting_slides/'.$meeting->id, 'public');
            $data['kind'] = 'image';
        }
        unset($data['image']);
        $slide->update($data);

        return response()->json($this->meetings->presentSlide($slide->fresh()));
    }

    public function destroySlide(Request $request, Meeting $meeting, MeetingAgendaItem $item, MeetingSlide $slide)
    {
        $this->assertManage($request, $meeting);
        $this->assertAgenda($meeting, $item);
        if ((int) $slide->meeting_agenda_item_id !== (int) $item->id) {
            abort(404);
        }
        $slide->delete();

        return response()->json(null, 204);
    }

    public function start(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        if ($meeting->status === 'ended') {
            return response()->json(['message' => 'This meeting has already ended.'], 422);
        }
        $cursor = $this->meetings->firstCursor($meeting);
        $meeting->status = 'live';
        $meeting->started_at = $meeting->started_at ?: now();
        $meeting->current_agenda_item_id = $cursor['agenda_item_id'];
        $meeting->current_slide_id = $cursor['slide_id'];
        $meeting->save();
        MeetingEvent::create([
            'meeting_id' => $meeting->id,
            'type' => 'start',
            'agenda_item_id' => $cursor['agenda_item_id'],
            'slide_id' => $cursor['slide_id'],
            'at' => now(),
        ]);

        return response()->json($this->meetings->present($meeting->fresh()));
    }

    public function cursor(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        $data = $request->validate([
            'agenda_item_id' => 'nullable|integer',
            'slide_id' => 'nullable|integer',
        ]);
        $meeting->current_agenda_item_id = array_key_exists('agenda_item_id', $data)
            ? $data['agenda_item_id']
            : $meeting->current_agenda_item_id;
        $meeting->current_slide_id = array_key_exists('slide_id', $data)
            ? $data['slide_id']
            : $meeting->current_slide_id;
        $meeting->save();
        MeetingEvent::create([
            'meeting_id' => $meeting->id,
            'type' => 'cursor',
            'agenda_item_id' => $meeting->current_agenda_item_id,
            'slide_id' => $meeting->current_slide_id,
            'at' => now(),
        ]);

        return response()->json($this->meetings->present($meeting->fresh()));
    }

    public function end(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        if ($meeting->status === 'ended') {
            return response()->json($this->meetings->present($meeting));
        }
        $meeting->status = 'ended';
        $meeting->ended_at = now();
        $meeting->save();
        MeetingEvent::create([
            'meeting_id' => $meeting->id,
            'type' => 'end',
            'at' => now(),
        ]);
        $this->meetings->queueProcess($meeting);

        return response()->json($this->meetings->present($meeting->fresh()));
    }

    public function process(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        $email = $request->exists('email') ? $request->boolean('email') : null;
        app(MeetingCompletionService::class)->process($meeting, true, $email);

        return response()->json($this->meetings->present($meeting->fresh()));
    }

    public function storeRecording(Request $request, Meeting $meeting)
    {
        if (! $this->meetings->canView($request->user(), $meeting)) {
            abort(403);
        }
        $data = $request->validate([
            'kind' => 'nullable|in:presenter_audio,attendee_audio,screen,upload',
            'audio' => 'nullable|file|max:51200',
        ]);
        $member = $meeting->members()->where('user_id', $request->user()->id)->first();
        $kind = $data['kind'] ?? ($this->meetings->canManage($request->user(), $meeting) ? 'presenter_audio' : 'attendee_audio');
        $media = app(MeetingRecordingService::class);
        $recording = $media->startTake($meeting, $member, $request->user()->id, $kind);
        if ($request->hasFile('audio')) {
            $media->storeFile($recording, $request->file('audio'));
            if ($meeting->status === 'ended') {
                $this->meetings->queueProcess($meeting);
            }
        }

        return response()->json($this->meetings->presentRecording($recording->fresh()), 201);
    }

    public function storeChunk(Request $request, Meeting $meeting, $recording)
    {
        if (! $this->meetings->canView($request->user(), $meeting)) {
            abort(403);
        }
        $row = $meeting->recordings()->findOrFail($recording);
        if ($row->user_id && (int) $row->user_id !== (int) $request->user()->id && ! $this->meetings->canManage($request->user(), $meeting)) {
            abort(403);
        }
        $request->validate([
            'chunk' => 'required|file|max:2048',
            'seq' => 'required|integer|min:0',
            'duration_ms' => 'nullable|integer',
        ]);
        $chunk = app(MeetingRecordingService::class)->storeChunk(
            $row,
            $request->file('chunk'),
            (int) $request->input('seq'),
            $request->input('duration_ms') ? (int) $request->input('duration_ms') : null
        );

        return response()->json(['id' => $chunk->id, 'seq' => $chunk->seq], 201);
    }

    public function storeActionItem(Request $request, Meeting $meeting)
    {
        $this->assertManage($request, $meeting);
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'details' => 'nullable|string',
            'assignee_name' => 'nullable|string|max:255',
            'assignee_email' => 'nullable|email',
            'assignee_user_id' => 'nullable|integer|exists:users,id',
            'due_on' => 'nullable|date',
            'status' => 'nullable|in:open,done',
        ]);
        $data['meeting_id'] = $meeting->id;
        $data['order'] = ((int) $meeting->actionItems()->max('order')) + 1;
        $item = MeetingActionItem::create($data);

        return response()->json($this->meetings->presentActionItem($item), 201);
    }

    public function updateActionItem(Request $request, Meeting $meeting, MeetingActionItem $item)
    {
        $this->assertManage($request, $meeting);
        if ((int) $item->meeting_id !== (int) $meeting->id) {
            abort(404);
        }
        $data = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'details' => 'nullable|string',
            'assignee_name' => 'nullable|string|max:255',
            'due_on' => 'nullable|date',
            'status' => 'nullable|in:open,done',
        ]);
        $item->update($data);

        return response()->json($this->meetings->presentActionItem($item->fresh()));
    }

    public function destroyActionItem(Request $request, Meeting $meeting, MeetingActionItem $item)
    {
        $this->assertManage($request, $meeting);
        if ((int) $item->meeting_id !== (int) $meeting->id) {
            abort(404);
        }
        $item->delete();

        return response()->json(null, 204);
    }

    private function assertManage(Request $request, Meeting $meeting): void
    {
        if (! $this->meetings->canManage($request->user(), $meeting)) {
            abort(403);
        }
    }

    private function assertAgenda(Meeting $meeting, MeetingAgendaItem $item): void
    {
        if ((int) $item->meeting_id !== (int) $meeting->id) {
            abort(404);
        }
    }
}
