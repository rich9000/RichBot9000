<?php

namespace App\Http\Controllers;

use App\Models\SurveyAnswer;
use App\Models\SurveyContact;
use App\Models\SurveyResponse;
use App\Support\SurveyProgress;
use App\Support\SurveySkipLogic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SurveyTakeController extends Controller
{
    public function show(string $token)
    {
        $surveyContact = $this->contactFromToken($token);
        if (!$surveyContact) {
            return response()->json(['message' => 'This survey link is invalid or has expired.'], 404);
        }

        $survey = $surveyContact->campaign?->survey;
        if (!$survey) {
            return response()->json(['message' => 'Survey not found.'], 404);
        }

        $survey->load(['questions' => function ($query) {
            $query->orderBy('order');
        }]);

        $contact = $surveyContact->contactGroup?->contact;
        $response = SurveyProgress::responseFor($surveyContact, false);
        $completed = $surveyContact->status === 'completed' || ($response && $response->completed_at);
        $webAnswers = $response
            ? SurveyProgress::webAnswers($response, $survey->questions)
            : [];

        return response()->json([
            'completed' => (bool) $completed,
            'started_at' => $response?->started_at,
            'answers' => $webAnswers,
            'survey' => [
                'id' => $survey->id,
                'title' => $survey->title,
                'description' => $survey->description,
                'questions' => $survey->questions,
            ],
            'contact' => [
                'name' => $surveyContact->contactGroup?->name,
                'email' => $contact?->email,
            ],
        ]);
    }

    public function store(Request $request, string $token)
    {
        $surveyContact = $this->contactFromToken($token);
        if (!$surveyContact) {
            return response()->json(['message' => 'This survey link is invalid or has expired.'], 404);
        }

        if ($surveyContact->status === 'completed') {
            return response()->json(['message' => 'This survey was already submitted.', 'completed' => true], 409);
        }

        $validator = Validator::make($request->all(), [
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|integer|exists:survey_questions,id',
            'answers.*.answer_text' => 'nullable|string',
            'answers.*.answer_data' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $survey = $surveyContact->campaign?->survey;
        $questions = $survey?->questions()->orderBy('order')->get() ?? collect();
        $validIds = $questions->pluck('id');
        foreach ($request->answers as $answerData) {
            if (!$validIds->contains((int) $answerData['question_id'])) {
                return response()->json(['message' => 'An answer does not belong to this survey.'], 422);
            }
        }

        $answerMap = SurveySkipLogic::mapFromTakePayload($request->answers);
        $visible = SurveySkipLogic::visible($questions, $answerMap);
        $visibleIds = $visible->pluck('id')->map(fn ($id) => (int) $id)->all();
        $submittedById = [];
        foreach ($request->answers as $answerData) {
            $submittedById[(int) $answerData['question_id']] = $answerData;
        }

        foreach ($visible as $question) {
            $row = $submittedById[(int) $question->id] ?? null;
            $value = $row ? [
                'text' => $row['answer_text'] ?? null,
                'data' => $row['answer_data'] ?? null,
            ] : null;
            if ($question->required && ! SurveySkipLogic::hasAnswerValue($value)) {
                return response()->json([
                    'message' => 'Please answer: '.$question->question_text,
                ], 422);
            }
        }

        $answersToSave = array_values(array_filter(
            $request->answers,
            fn ($row) => in_array((int) $row['question_id'], $visibleIds, true)
                && SurveySkipLogic::hasAnswerValue([
                    'text' => $row['answer_text'] ?? null,
                    'data' => $row['answer_data'] ?? null,
                ])
        ));

        DB::beginTransaction();
        try {
            $response = SurveyProgress::responseFor($surveyContact, true);
            $response->survey_id = $surveyContact->campaign->survey_id;
            $response->survey_campaign_id = $surveyContact->survey_campaign_id;
            $response->started_at = $response->started_at ?? $request->started_at ?? now();
            $response->completed_at = now();
            $response->save();

            foreach ($answersToSave as $answerData) {
                $questionId = (int) $answerData['question_id'];
                SurveyAnswer::updateOrCreate(
                    [
                        'survey_response_id' => $response->id,
                        'question_id' => $questionId,
                    ],
                    [
                        'survey_question_id' => $questionId,
                        'survey_campaign_id' => $surveyContact->survey_campaign_id,
                        'answer_text' => $answerData['answer_text'] ?? null,
                        'answer_data' => $answerData['answer_data'] ?? null,
                    ]
                );
            }

            $surveyContact->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            DB::commit();

            $campaign = $surveyContact->campaign;
            if ($campaign) {
                app(\App\Services\SurveyResponseCompletionService::class)->queue($response->fresh());
                app(\App\Services\SurveyCampaignCompletionService::class)->syncStatus($campaign);
                app(\App\Services\SurveyCampaignCompletionService::class)->queue($campaign);
            }

            return response()->json([
                'message' => 'Survey response submitted successfully',
                'completed' => true,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Failed to submit survey response', 'error' => $e->getMessage()], 500);
        }
    }

    private function contactFromToken(string $token): ?SurveyContact
    {
        $id = Cache::get('survey_take:'.$token);
        if (!$id) {
            return null;
        }

        return SurveyContact::with([
            'campaign.survey',
            'contactGroup.contact:id,email,phone',
        ])->find($id);
    }
}
