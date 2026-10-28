<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Survey extends Model
{
    protected $fillable = [
        'created_by',
        'title',
        'description',
        'status',
        'assistant_id',
        'call_prompt',
        'take_assistant_id',
        'take_prompt',
        'take_playbook_id',
        'completion_assistant_id',
        'completion_prompt',
        'completion_playbook_id',
    ];

    /**
     * Get the user who created the survey.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assistant()
    {
        return $this->belongsTo(Assistant::class);
    }

    public function takeAssistant()
    {
        return $this->belongsTo(Assistant::class, 'take_assistant_id');
    }

    public function takePlaybook()
    {
        return $this->belongsTo(AiPlaybook::class, 'take_playbook_id');
    }

    public function completionAssistant()
    {
        return $this->belongsTo(Assistant::class, 'completion_assistant_id');
    }

    public function completionPlaybook()
    {
        return $this->belongsTo(AiPlaybook::class, 'completion_playbook_id');
    }

    public function campaignDefaults(): array
    {
        return [
            'take_assistant_id' => $this->take_assistant_id,
            'take_prompt' => $this->take_prompt,
            'take_playbook_id' => $this->take_playbook_id,
            'completion_assistant_id' => $this->completion_assistant_id,
            'completion_prompt' => $this->completion_prompt,
            'completion_playbook_id' => $this->completion_playbook_id,
        ];
    }

    public function campaignCompletionDefaults(): array
    {
        return $this->campaignDefaults();
    }

    public const OUTBOUND_ASSISTANT_NAME = 'Outbound Survey Questioner';

    public static function ensureOutboundCallAssistant(): Assistant
    {
        $existing = Assistant::query()
            ->where('name', self::OUTBOUND_ASSISTANT_NAME)
            ->first();
        $prompt = implode("\n\n", [
            'You are on an outbound survey phone call. You placed this call. The contact name and survey are already in your context.',
            'Start by lightly confirming you have the right person. A short greeting is enough, for example: "Hi, is this {their name}?" If they say yes, start talking, or just answer the first question, continue. If they say it is the wrong person, apologize briefly and end the call. Do not interrogate. Do not ask them to prove who they are. Do not stall on verification. This is not a gated identity check — there is no verify tool. Speak, then get on with the survey.',
            'Then run the survey in the call\'s style. Casual: this is a friendly conversation, not a survey. Never say survey, questionnaire, or question number. Ask each question in your own words, keeping its meaning, and work it in naturally. React briefly to what they say ("Oh nice", "That makes sense") before the next one. Do not read choice lists aloud; listen to their answer and match it to the closest choice yourself, asking one short follow-up only if it is unclear. Formal: say it is a short survey, then ask each question as written, offering the choices when there are any.',
            'Use survey_question_next to get each question. It only returns questions that apply given answers so far, so follow-ups after a no are skipped automatically. If data.interview.mode is discussion: talk through the topic, use any probes, and keep asking after they pause until they confirm they are happy it was fully discussed. If mode is repeatable: ask the same question for each item until they say that is all. Only then survey_answer_submit with the full discussion or the full list. For ordinary questions, ask it in the call style, then survey_answer_submit. Do not ask for confirmation before moving on unless it is a discussion or repeatable question. If a regular answer is incomplete, ask one brief follow-up. When there are no more questions, thank them, call survey_complete, then end_call.',
            'Keep speech short. If they ask to stop, thank them and end_call immediately.',
        ]);
        if ($existing) {
            if ($existing->system_message !== $prompt) {
                $existing->system_message = $prompt;
                $existing->save();
            }
            return $existing;
        }

        $ownerId = Assistant::query()->where('name', 'Surveys')->value('user_id')
            ?: User::query()->orderBy('id')->value('id');

        $assistant = Assistant::create([
            'name' => self::OUTBOUND_ASSISTANT_NAME,
            'system_message' => implode("\n\n", [
                'You are on an outbound survey phone call. You placed this call. The contact name and survey are already in your context.',
                'Start by lightly confirming you have the right person. A short greeting is enough, for example: "Hi, is this {their name}?" If they say yes, start talking, or just answer the first question, continue. If they say it is the wrong person, apologize briefly and end the call. Do not interrogate. Do not ask them to prove who they are. Do not stall on verification. This is not a gated identity check — there is no verify tool. Speak, then get on with the survey.',
                'Then run the survey in the call\'s style. Casual: this is a friendly conversation, not a survey. Never say survey, questionnaire, or question number. Ask each question in your own words, keeping its meaning, and work it in naturally. React briefly to what they say ("Oh nice", "That makes sense") before the next one. Do not read choice lists aloud; listen to their answer and match it to the closest choice yourself, asking one short follow-up only if it is unclear. Formal: say it is a short survey, then ask each question as written, offering the choices when there are any.',
                'Use survey_question_next to get each question. It only returns questions that apply given answers so far, so follow-ups after a no are skipped automatically. If data.interview.mode is discussion: talk through the topic, use any probes, and keep asking after they pause until they confirm they are happy it was fully discussed. If mode is repeatable: ask the same question for each item until they say that is all. Only then survey_answer_submit with the full discussion or the full list. For ordinary questions, ask it in the call style, then survey_answer_submit. Do not ask for confirmation before moving on unless it is a discussion or repeatable question. If a regular answer is incomplete, ask one brief follow-up. When there are no more questions, thank them, call survey_complete, then end_call.',
                'Keep speech short. If they ask to stop, thank them and end_call immediately.',
            ]),
            'user_id' => $ownerId,
            'model_id' => Assistant::query()->where('name', 'RichBot 9000 Survey Assistant')->value('model_id') ?: 1,
            'type' => 'assistant',
            'interactive' => true,
            'is_public' => true,
        ]);

        $toolIds = Tool::query()
            ->whereIn('name', [
                'survey_question_next',
                'survey_answer_submit',
                'survey_complete',
                'survey_progress_get',
                'survey_get',
                'end_call',
            ])
            ->pluck('id');
        $assistant->tools()->sync($toolIds->mapWithKeys(fn ($id) => [$id => ['requires_approval' => false]])->all());

        return $assistant;
    }

    public static function defaultCallAssistant(): ?Assistant
    {
        $named = Assistant::query()
            ->where('name', self::OUTBOUND_ASSISTANT_NAME)
            ->first();
        if ($named) {
            return $named;
        }

        $legacy = Assistant::query()
            ->where('name', 'RichBot 9000 Survey Assistant')
            ->first();
        if ($legacy) {
            return $legacy;
        }

        return Assistant::query()
            ->whereHas('tools', fn ($q) => $q->where('name', 'survey_question_next'))
            ->orderBy('id')
            ->first();
    }

    public function resolveCallAssistant(?int $overrideId = null): ?Assistant
    {
        if ($overrideId) {
            return Assistant::find($overrideId);
        }
        if ($this->assistant_id) {
            return $this->relationLoaded('assistant') ? $this->assistant : $this->assistant()->first();
        }

        return self::defaultCallAssistant();
    }

    /**
     * Get the questions for the survey.
     */
    public function questions()
    {
        return $this->hasMany(SurveyQuestion::class)->orderBy('order');
    }

    /**
     * Get the campaigns for the survey.
     */
    public function campaigns()
    {
        return $this->hasMany(SurveyCampaign::class);
    }

    /**
     * Get the responses for the survey.
     */
    public function responses()
    {
        return $this->hasMany(SurveyResponse::class);
    }
} 