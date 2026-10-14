<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SurveyCampaign extends Model
{
    protected $fillable = [
        'survey_id',
        'created_by',
        'name',
        'description',
        'start_date',
        'end_date',
        'status',
        'kind',
        'invite_channel',
        'take_assistant_id',
        'take_prompt',
        'take_playbook_id',
        'completion_assistant_id',
        'completion_prompt',
        'completion_playbook_id',
        'completion_run_at',
        'completion_conversation_id',
        'completion_error',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'completion_run_at' => 'datetime',
    ];

    protected $appends = [
        'status_warning',
    ];

    public function getStatusWarningAttribute(): ?string
    {
        if ($this->status === 'pending' && $this->start_date && $this->start_date->copy()->endOfDay()->lt(now())) {
            return 'The start date has passed and this campaign is still pending. It was not started automatically.';
        }

        return null;
    }

    public function takeAssistant()
    {
        return $this->belongsTo(Assistant::class, 'take_assistant_id');
    }

    public function takePlaybook()
    {
        return $this->belongsTo(AiPlaybook::class, 'take_playbook_id');
    }

    public function resolvedTakeAssistant(): ?Assistant
    {
        $this->loadMissing(['takeAssistant', 'survey.takeAssistant']);

        return $this->takeAssistant ?: $this->survey?->takeAssistant;
    }

    public function resolvedTakePlaybook(): ?AiPlaybook
    {
        $this->loadMissing(['takePlaybook', 'survey.takePlaybook']);

        return $this->takePlaybook ?: $this->survey?->takePlaybook;
    }

    public function resolvedTakePrompt(): ?string
    {
        $this->loadMissing('survey:id,take_prompt');
        $own = trim((string) $this->take_prompt);

        return $own !== '' ? $this->take_prompt : $this->survey?->take_prompt;
    }

    public function completionAssistant()
    {
        return $this->belongsTo(Assistant::class, 'completion_assistant_id');
    }

    public function resolvedCompletionAssistant(): ?Assistant
    {
        $this->loadMissing(['completionAssistant', 'survey.completionAssistant']);

        return $this->completionAssistant ?: $this->survey?->completionAssistant;
    }

    public function resolvedCompletionPlaybook(): ?AiPlaybook
    {
        $this->loadMissing(['completionPlaybook', 'survey.completionPlaybook']);

        return $this->completionPlaybook ?: $this->survey?->completionPlaybook;
    }

    public function resolvedCompletionPrompt(): ?string
    {
        $this->loadMissing('survey:id,completion_prompt');
        $own = trim((string) $this->completion_prompt);

        return $own !== '' ? $this->completion_prompt : $this->survey?->completion_prompt;
    }

    public function completionConversation()
    {
        return $this->belongsTo(Conversation::class, 'completion_conversation_id');
    }

    /**
     * Get the survey that owns the campaign.
     */
    public function survey()
    {
        return $this->belongsTo(Survey::class);
    }

    /**
     * Get the user who created the campaign.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the survey contacts for the campaign.
     */
    public function surveyContacts()
    {
        return $this->hasMany(SurveyContact::class);
    }

    /**
     * Get the responses for the campaign.
     */
    public function responses()
    {
        return $this->hasMany(SurveyResponse::class);
    }

    /**
     * Get the contacts for the campaign through contact groups.
     */
    public function contacts()
    {
        return $this->belongsToMany(Contact::class, 'contact_groups')
            ->where('groupable_type', SurveyCampaign::class)
            ->where('groupable_id', $this->id)
            ->withPivot(['name', 'type', 'allowed_to_contact'])
            ->withTimestamps();
    }
} 