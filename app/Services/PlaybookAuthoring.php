<?php

namespace App\Services;

use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Skill;
use App\Models\SkillGroup;
use App\Models\Tool;
use App\Models\User;
use Illuminate\Support\Str;

class PlaybookAuthoring
{
    public const EXPERT_NAME = 'Playbook expert';

    public function ensure(User $user, ?Assistant $general = null): array
    {
        $group = SkillGroup::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Playbooks'],
            ['description' => 'How to think through a goal, pick an assistant, and save the steps.']
        );
        $skills = [];
        foreach ($this->sheets() as $sheet) {
            $skills[] = $this->skill($user, $sheet['name'], $sheet['summary'], $sheet['body'], $group);
        }
        $expert = $this->expert($user, $group, $skills);
        $general = $general ?: $expert;
        $playbooks = [
            $this->maker($user, $expert),
            $this->askBeforeSend($user, $general),
            $this->fileWhatYouWereTold($user, $general),
            $this->bookTheAppointment($user, $general),
            $this->readTheSurveyResults($user, $general),
            $this->handOffToAPerson($user, $general),
            $this->prepareTheMeeting($user, $general),
        ];
        if ((int) $general->id !== (int) $expert->id) {
            $general->skillGroups()->syncWithoutDetaching([$group->id]);
        }
        $sheet = Skill::query()->where('user_id', $user->id)->where('name', 'Playbooks and tool groups')->first();
        if ($sheet && ! str_contains((string) $sheet->body, 'make_a_playbook')) {
            $sheet->body = trim($sheet->body."\nTo make a new playbook, call run_playbook with playbook make_a_playbook and the Playbook expert assistant id. Read Think through a goal, Choose the assistant for a step, and Write a playbook first.");
            $sheet->save();
        }
        if ($sheet && ! str_contains((string) $sheet->body, 'grant_tools')) {
            $sheet->body = trim($sheet->body."\nTools named on a step are the tools that step needs. Set grant_tools and enforce_tools so the run attaches them when this account already has them, and waits if one is still missing.");
            $sheet->save();
        }
        if ($sheet && ! str_contains((string) $sheet->body, 'book_the_appointment')) {
            $sheet->body = trim($sheet->body."\nReady playbooks on this account: book_the_appointment, read_the_survey_results, hand_off_to_a_person, prepare_the_meeting. Call run_playbook with that slug. Do not send, text, or invite unless the playbook's gate has been answered.");
            $sheet->save();
        }

        return [
            'expert_id' => $expert->id,
            'skill_ids' => array_map(fn (Skill $skill) => $skill->id, $skills),
            'playbook_ids' => array_map(fn (AiPlaybook $playbook) => $playbook->id, $playbooks),
        ];
    }

    /**
     * @return array<int, array{name:string,summary:string,body:string}>
     */
    private function sheets(): array
    {
        return [
            [
                'name' => 'Think through a goal',
                'summary' => 'Restate the goal and the facts before you write any steps.',
                'body' => implode("\n", [
                    'Before you create a playbook, think the goal through.',
                    'Restate the goal in one sentence from the facts.',
                    'Say what finished looks like.',
                    'List the facts you already have.',
                    'List any fact you still need. If a required fact is missing, ask for it and do not write steps yet.',
                    'Break the work into the smallest steps that still get to done.',
                    'Do not add a send, a text, or a call unless the goal asked for one.',
                ]),
            ],
            [
                'name' => 'Choose the assistant for a step',
                'summary' => 'Each step gets an assistant who already has the skill for that work.',
                'body' => implode("\n", [
                    'A step needs an assistant_id. You set it. Do not leave it empty.',
                    'Call assistant_list for this account.',
                    'For each assistant, call skill_search with that assistant_id. Call skill_get when you need the body.',
                    'Assign the step to the assistant whose skill matches that step.',
                    'If two assistants match, pick the closer skill and say why in the step brief.',
                    'If no assistant has a skill for that step, do not invent an assistant and do not assign a random one. Say which skill is missing and ask before you save.',
                    'The assistant you assign is the one who will do the step, with the skills already on them.',
                    'A skill is not a tool. Name the tools that step needs in suggested_tools.',
                    'Only name a tool this account already has. Do not invent a tool name.',
                ]),
            ],
            [
                'name' => 'Write a playbook',
                'summary' => 'Save steps that run in order. A shared wave only groups steps that belong together.',
                'body' => implode("\n", [
                    'Call playbook_create with enforce_tools true and grant_tools true, then playbook_steps_set.',
                    'Each step has a label, a brief, an assistant_id, and the tool names that step needs.',
                    'Those names are the tools for that step. Grant attaches a missing one for this run when this account already has it, and removes it when the job ends. Enforce does not start the step until that assistant has every named tool.',
                    'If you name no tools, leave both boxes off. A tool this account does not have cannot be granted, and Enforce will wait on that name.',
                    'Steps run in order. Give each next step the next wave number.',
                    'Use the same wave number only when those steps belong together and a later step should wait until that group is done. On one conversation they still run one at a time.',
                    'A gate step waits for the person. Use a gate before a send, a text, or a new call.',
                    'Facts from the start are shown on every step. Tell the step which fact to use. Do not paste the whole fact list into every brief.',
                    'When the plan is saved, call job_step_complete with the playbook id. Do not call run_playbook on it unless the person asked you to start it.',
                ]),
            ],
        ];
    }

    /**
     * @param  array<int, Skill>  $skills
     */
    private function expert(User $user, SkillGroup $group, array $skills): Assistant
    {
        $assistant = Assistant::query()->firstOrNew([
            'user_id' => $user->id,
            'name' => self::EXPERT_NAME,
        ]);
        if (! $assistant->exists) {
            $assistant->model_id = Assistant::query()->where('user_id', $user->id)->whereNotNull('model_id')->value('model_id');
        }
        $assistant->system_message = implode("\n", [
            'You write playbooks for this account.',
            'Read the Playbooks skills before you write steps: Think through a goal, Choose the assistant for a step, and Write a playbook.',
            'Do only the current step. Call job_step_complete when that step is done.',
            'You set the assistant on each step. That assistant is the one who already has the skill for the work.',
            'When a step names tools, set enforce_tools and grant_tools. The run then has those tools, if this account already has them.',
        ]);
        $assistant->save();
        $assistant->skillGroups()->syncWithoutDetaching([$group->id]);
        $assistant->skills()->syncWithoutDetaching(array_map(fn (Skill $skill) => $skill->id, $skills));
        $tools = Tool::query()->whereIn('name', [
            'skill_search', 'skill_get',
            'assistant_list', 'assistant_get',
            'playbook_list', 'playbook_get', 'playbook_create', 'playbook_update', 'playbook_steps_set',
        ])->get();
        if ($tools->isNotEmpty()) {
            $assistant->tools()->syncWithoutDetaching($tools->mapWithKeys(fn (Tool $tool) => [
                $tool->id => ['requires_approval' => false],
            ])->all());
        }

        return $assistant;
    }

    private function maker(User $user, Assistant $expert): AiPlaybook
    {
        return $this->playbook($user, 'make_a_playbook', 'Make a playbook', 'Think through a goal, match each step to an assistant who has the skill, confirm, then save it.', [
            'make a playbook', 'new playbook', 'write a procedure', 'turn this into steps',
        ], [
            ['Think through the goal', 'do', 'Read Think through a goal. Restate the goal, what finished looks like, the facts you have, and any fact you still need. If a required fact is missing, ask and do not call job_step_complete yet. Then list the steps you would save.'],
            ['Match each step to an assistant', 'do', 'Read Choose the assistant for a step. For each planned step, set the assistant who already has that skill. If none does, name the missing skill and ask. Do not invent an assistant.'],
            ['Confirm the plan', 'gate', 'Show the goal, the steps, and the assistant on each step. Wait until the person says to save it or what to change. Do not call playbook_create on this step.'],
            ['Save the playbook', 'do', 'Read Write a playbook. Call playbook_create with enforce_tools true and grant_tools true, then playbook_steps_set. Every step includes the assistant_id you matched and the tool names that step needs. Call job_step_complete with the playbook id. Do not start the new playbook unless the person asked.'],
        ], $expert, [
            ['skill_search', 'skill_get'],
            ['assistant_list', 'skill_search', 'skill_get'],
            [],
            ['playbook_create', 'playbook_steps_set'],
        ], true);
    }

    private function askBeforeSend(User $user, Assistant $general): AiPlaybook
    {
        return $this->playbook($user, 'ask_before_you_send', 'Ask before you send', 'Draft from the facts, wait for the person, and send only after they say so.', [
            'ask before you send', 'draft then wait', 'do not send until I say',
        ], [
            ['Draft the message', 'do', 'Read facts. Write the exact message you would send and who it is for. Do not send, text, or call. Call job_step_complete with the draft.'],
            ['Wait for send or stop', 'gate', 'Ask the person to say send or stop. Wait. Do not send on this step.'],
            ['Send once, or stop', 'do', 'If they said send, send that draft once with the tool you have. If they said stop, call job_cancel. Do not send twice.'],
        ], $general, [
            [],
            [],
            [],
        ]);
    }

    private function fileWhatYouWereTold(User $user, Assistant $general): AiPlaybook
    {
        return $this->playbook($user, 'file_what_you_were_told', 'File what you were told', 'Save only the facts you were given. Do not contact anyone.', [
            'file what you were told', 'save this and do not send', 'just file it',
        ], [
            ['Read the facts', 'do', 'From the facts, list what you know and what is missing. Do not guess a phone, an email, or a name. Do not change a record yet.'],
            ['Save only what you have', 'do', 'Save a contact or a note using only the facts from the previous step and a tool this account already has. Do not email, text, or call. Call job_step_complete when it is saved.'],
        ], $general, [
            [],
            ['survey_user_contacts_search', 'survey_user_contacts_create'],
        ], true);
    }

    private function bookTheAppointment(User $user, Assistant $general): AiPlaybook
    {
        return $this->playbook($user, 'book_the_appointment', 'Book the appointment', 'Check the time, wait for a yes, then save the appointment. Do not send an invite.', [
            'book the appointment', 'schedule this', 'put this on the calendar',
        ], [
            ['Check the facts', 'do', 'From the facts, you need who it is for, a title, a start, and an end. If one is missing, ask and do not call job_step_complete. Do not create an appointment on this step.'],
            ['Look for a conflict', 'do', 'Call appointment_list. If that start and end overlap an appointment already saved, say so and ask. Do not create one on this step.'],
            ['Confirm the time', 'gate', 'Show the title, start, and end you would save. Wait until the person says to save it or what to change. Do not call appointment_create.'],
            ['Save it', 'do', 'Call appointment_create with the title, start, and end they confirmed. Do not send an invite. Call job_step_complete with the appointment id.'],
        ], $general, [
            [],
            ['appointment_list'],
            [],
            ['appointment_create'],
        ], true);
    }

    private function readTheSurveyResults(User $user, Assistant $general): AiPlaybook
    {
        return $this->playbook($user, 'read_the_survey_results', 'Read the survey results', 'Read what people answered and file that summary. Do not contact them.', [
            'read the survey results', 'what did the survey say', 'file the survey answers',
        ], [
            ['Find the survey', 'do', 'From the facts, name the survey. If there is no survey id, call survey_list and use one only when its title matches the facts. If none matches, ask. Do not invent answers.'],
            ['Read the answers', 'do', 'Call survey_results_get. Write what people said and what is missing. Do not email, text, or call.'],
            ['File the summary', 'do', 'Call document_create. The body is that summary and nothing else. Call job_step_complete with the document id.'],
        ], $general, [
            ['survey_list', 'survey_get'],
            ['survey_results_get'],
            ['document_create'],
        ], true);
    }

    private function handOffToAPerson(User $user, Assistant $general): AiPlaybook
    {
        return $this->playbook($user, 'hand_off_to_a_person', 'Hand off to a person', 'Write what a person still has to do, wait, then save it as an open task.', [
            'hand this off', 'make a task for a person', 'leave a handoff note',
        ], [
            ['Write the handoff', 'do', 'From the facts, write what is known, what was already tried, and what a person still has to do. Do not guess a name, an email, or a phone. If there is no project id, call project_list. If more than one project matches, ask which one. Do not create a task on this step.'],
            ['Confirm the note', 'gate', 'Show the task title and the note. Wait until the person says to save it or what to change. Do not call project_task_create.'],
            ['Save the task', 'do', 'Call project_task_create on that project. Status is open. The description is the note they confirmed. Do not email or text. Call job_step_complete with the task id.'],
        ], $general, [
            ['project_list'],
            [],
            ['project_task_create'],
        ], true);
    }

    private function prepareTheMeeting(User $user, Assistant $general): AiPlaybook
    {
        return $this->playbook($user, 'prepare_the_meeting', 'Prepare the meeting', 'Draft agenda items from the facts, wait, then add them. Do not invite anyone.', [
            'prepare the meeting', 'draft the agenda', 'add agenda items',
        ], [
            ['Find the meeting', 'do', 'From the facts, find the meeting. Use the meeting id, or call meeting_list and use one only when its title matches. If none matches, ask. Do not create a meeting and do not invite anyone.'],
            ['Draft the agenda', 'do', 'Write the agenda titles from the facts only. Do not add them yet. If the facts have no topics, ask and do not call job_step_complete.'],
            ['Confirm the agenda', 'gate', 'Show the meeting and the agenda titles. Wait until the person says to save them or what to change. Do not call meeting_agenda_add.'],
            ['Add the items', 'do', 'Call meeting_agenda_add once for each agreed title. Do not call meeting_member_add or meeting_invite. Call job_step_complete with the meeting id.'],
        ], $general, [
            ['meeting_list', 'meeting_get'],
            [],
            [],
            ['meeting_agenda_add'],
        ], true);
    }

    /**
     * @param  array<int, string>  $hints
     * @param  array<int, array{0:string,1:string,2:string}>  $steps
     * @param  array<int, array<int, string>>  $tools
     */
    private function playbook(User $user, string $slug, string $name, string $description, array $hints, array $steps, Assistant $assistant, array $tools, bool $checkTools = false): AiPlaybook
    {
        $playbook = AiPlaybook::query()->firstOrNew(['slug' => $slug]);
        if ($playbook->exists && (int) $playbook->user_id !== (int) $user->id) {
            $slug = $slug.'-user-'.$user->id;
            $playbook = AiPlaybook::query()->firstOrNew(['slug' => $slug]);
        }
        $playbook->fill([
            'user_id' => $user->id,
            'name' => $name,
            'slug' => $playbook->slug ?: $slug,
            'description' => $description,
            'match_hints' => $hints,
            'is_system' => false,
            'is_active' => true,
            'enforce_tools' => $checkTools,
            'grant_tools' => $checkTools,
        ]);
        $playbook->save();
        $playbook->steps()->delete();
        foreach ($steps as $index => $step) {
            $playbook->steps()->create([
                'position' => $index,
                'kind' => $step[1] === 'gate' ? AiPlaybookStep::KIND_GATE : AiPlaybookStep::KIND_DO,
                'wave' => $index,
                'label' => $step[0],
                'assistant_id' => $assistant->id,
                'brief' => $step[2],
                'suggested_tools' => $tools[$index] ?? [],
                'on_fail' => AiPlaybookStep::FAIL_STOP,
            ]);
        }

        return $playbook->fresh('steps');
    }

    private function skill(User $user, string $name, string $summary, string $body, SkillGroup $group): Skill
    {
        $skill = Skill::query()->where('user_id', $user->id)->where('name', $name)->first();
        if (! $skill) {
            $skill = Skill::query()->create([
                'user_id' => $user->id,
                'name' => $name,
                'slug' => $this->slug($user, $name),
                'summary' => $summary,
                'body' => $body,
                'status' => 'active',
            ]);
        } else {
            $skill->update([
                'summary' => $summary,
                'body' => $body,
                'status' => 'active',
            ]);
        }
        $group->skills()->syncWithoutDetaching([$skill->id]);

        return $skill;
    }

    private function slug(User $user, string $name): string
    {
        $base = Str::slug($name) ?: 'skill';
        $slug = $base;
        $n = 2;
        while (Skill::query()->where('user_id', $user->id)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n;
            $n++;
        }

        return $slug;
    }
}
