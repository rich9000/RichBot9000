<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SurveyResponse extends Model
{
    protected $fillable = [
        'survey_id',
        'survey_campaign_id',
        'survey_contact_id',
        'started_at',
        'completed_at',
        'take_run_at',
        'take_conversation_id',
        'take_error',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'take_run_at' => 'datetime',
    ];

    /**
     * Get the survey that owns the response.
     */
    public function survey()
    {
        return $this->belongsTo(Survey::class);
    }

    /**
     * Get the campaign that owns the response.
     */
    public function campaign()
    {
        return $this->belongsTo(SurveyCampaign::class, 'survey_campaign_id');
    }

    /**
     * Get the survey contact that owns the response.
     */
    public function surveyContact()
    {
        return $this->belongsTo(SurveyContact::class);
    }

    /**
     * Get the answers for the response.
     */
    public function answers()
    {
        return $this->hasMany(SurveyAnswer::class);
    }
} 