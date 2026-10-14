<?php

namespace App\Http\Controllers;

use App\Models\Survey;
use App\Models\SurveyCampaign;
use App\Models\SurveyContact;
use App\Models\SurveyResponse;
use App\Models\SurveyAnswer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SurveyResponseController extends Controller
{
    /**
     * Store a newly created response in storage.
     */
    public function store(Request $request, SurveyContact $surveyContact)
    {
        $validator = Validator::make($request->all(), [
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|integer|exists:survey_questions,id',
            'answers.*.answer_text' => 'nullable|string',
            'answers.*.answer_data' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Begin transaction to ensure data consistency
        DB::beginTransaction();
        
        try {
            // Create the response
            $response = SurveyResponse::create([
                'survey_id' => $surveyContact->campaign->survey_id,
                'survey_campaign_id' => $surveyContact->survey_campaign_id,
                'survey_contact_id' => $surveyContact->id,
                'started_at' => $request->started_at ?? now(),
                'completed_at' => now(),
            ]);

            // Create answers for each question
            foreach ($request->answers as $answerData) {
                $questionId = (int) $answerData['question_id'];
                SurveyAnswer::create([
                    'survey_response_id' => $response->id,
                    'survey_question_id' => $questionId,
                    'question_id' => $questionId,
                    'survey_campaign_id' => $surveyContact->survey_campaign_id,
                    'answer_text' => $answerData['answer_text'] ?? null,
                    'answer_data' => $answerData['answer_data'] ?? null,
                ]);
            }

            // Update the survey contact status
            $surveyContact->update([
                'status' => 'completed',
                'completed_at' => now()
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
                'response' => $response
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Failed to submit survey response', 'error' => $e->getMessage()], 500);
        }
    }

    public function show(SurveyResponse $response){

        $response->load(['surveyContact.contact:id,name,email,phone','answers.question']);

        return response()->json($response);


    }

    /**
     * Get responses for a campaign.
     */
    public function getResponses(SurveyCampaign $campaign)
    {
        $responses = $campaign->responses()
            ->with(['surveyContact.contactGroup.contact:id,email,phone', 'answers.question'])
            ->orderByDesc('id')
            ->get()
            ->map(function (SurveyResponse $response) {
                $group = $response->surveyContact?->contactGroup;
                $contact = $group?->contact;
                return [
                    'id' => $response->id,
                    'started_at' => $response->started_at,
                    'completed_at' => $response->completed_at,
                    'contact_name' => $group?->name ?: ($contact?->email ?: $contact?->phone),
                    'email' => $contact?->email,
                    'phone' => $contact?->phone,
                    'answers' => $response->answers->map(function (SurveyAnswer $answer) {
                        return [
                            'id' => $answer->id,
                            'question_id' => $answer->survey_question_id,
                            'question_text' => $answer->question?->question_text,
                            'answer_text' => $answer->answer_text,
                            'answer_data' => $answer->answer_data,
                        ];
                    })->values(),
                ];
            });

        return response()->json($responses);
    }

    /**
     * Get details of a response.
     */
    public function getResponseDetails(SurveyResponse $response)
    {
        $this->authorize('view', $response->survey);
        
        $response->load([
            'survey:id,title',
            'campaign:id,name',
            'surveyContact.contact:id,name,email,phone',
            'answers.question'
        ]);
        
        return response()->json($response);
    }
} 