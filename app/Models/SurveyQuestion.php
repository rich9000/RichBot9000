<?php

namespace App\Models;

use App\Support\SurveyQuestionTypes;
use App\Support\SurveySkipLogic;
use Illuminate\Database\Eloquent\Model;

class SurveyQuestion extends Model
{
    protected $fillable = [
        'survey_id',
        'question_text',
        'question_type',
        'options',
        'required',
        'order',
        'show_if_question_id',
        'show_if_answer',
    ];

    protected $casts = [
        'options' => 'array',
        'required' => 'boolean',
        'order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model) {
            $model->question_type = SurveyQuestionTypes::normalize($model->question_type);
        });
    }

    public function interviewMeta(): ?array
    {
        if (! SurveyQuestionTypes::isInterview($this->question_type)) {
            return null;
        }
        $probes = SurveyQuestionTypes::probes($this->options);

        return [
            'mode' => $this->question_type,
            'probes' => $probes,
            'instructions' => SurveyQuestionTypes::interviewInstructions($this->question_type, $probes),
        ];
    }

    public function showIfQuestion()
    {
        return $this->belongsTo(self::class, 'show_if_question_id');
    }

    public function showIfLabel($questions = null): ?string
    {
        return SurveySkipLogic::label($this, $questions ?? $this->survey?->questions ?? []);
    }

    /**
     * Get the survey that owns the question.
     */
    public function survey()
    {
        return $this->belongsTo(Survey::class);
    }

    /**
     * Get the answers for the question.
     */
    public function answers()
    {
        return $this->hasMany(SurveyAnswer::class);
    }
} 