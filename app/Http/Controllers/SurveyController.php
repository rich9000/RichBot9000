<?php

namespace App\Http\Controllers;

use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class SurveyController extends Controller
{
    /**
     * Display a listing of the surveys.
     */
    public function index(Request $request)
    {
        $query = Survey::with(['creator:id,name', 'assistant:id,name'])
            ->withCount(['questions', 'campaigns', 'responses'])
            ->orderBy('created_at', 'desc');
        $user = $request->user();
        if (! $user?->isAdmin() && (int) $user?->id !== 1) {
            $query->where('created_by', $user?->id);
        }
        $surveys = $query->get()
            ->map(fn (Survey $survey) => $this->presentSurvey($survey));
            
        return response()->json($surveys);
    }

    /**
     * Store a newly created survey in storage.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:draft,active,archived',
            'assistant_id' => 'nullable|integer|exists:assistants,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $assistantId = $this->validatedAssistantId($request, 'assistant_id');
        if ($request->exists('assistant_id') && $request->input('assistant_id') && ! $assistantId) {
            return response()->json(['message' => 'You cannot use that assistant.'], 403);
        }

        $survey = Survey::create([
            'title' => $request->title,
            'description' => $request->description,
            'status' => $request->status ?? 'draft',
            'created_by' => Auth::id(),
            'assistant_id' => $assistantId ?: Survey::defaultCallAssistant()?->id,
        ]);

        return response()->json($this->presentSurvey($survey), 201);
    }

    /**
     * Display the specified survey.
     */
    public function show(Survey $survey)
    {
        $this->authorize('view', $survey);
        
        $survey->load(['creator:id,name', 'assistant:id,name', 'takeAssistant:id,name', 'questions' => function($query) {
            $query->orderBy('order');
        }]);
        
        return response()->json($this->presentSurvey($survey));
    }

    /**
     * Update the specified survey in storage.
     */
    public function update(Request $request, Survey $survey)
    {
        $this->authorize('update', $survey);

        if ($request->input('take_assistant_id') === '') {
            $request->merge(['take_assistant_id' => null]);
        }
        if ($request->input('completion_assistant_id') === '') {
            $request->merge(['completion_assistant_id' => null]);
        }
        if ($request->input('take_playbook_id') === '') {
            $request->merge(['take_playbook_id' => null]);
        }
        if ($request->input('completion_playbook_id') === '') {
            $request->merge(['completion_playbook_id' => null]);
        }
        
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:draft,active,archived',
            'assistant_id' => 'nullable|integer|exists:assistants,id',
            'call_prompt' => 'nullable|string',
            'take_assistant_id' => 'nullable|integer|exists:assistants,id',
            'take_prompt' => 'nullable|string',
            'take_playbook_id' => 'nullable|integer|exists:ai_playbooks,id',
            'completion_assistant_id' => 'nullable|integer|exists:assistants,id',
            'completion_prompt' => 'nullable|string',
            'completion_playbook_id' => 'nullable|integer|exists:ai_playbooks,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $payload = [
            'title' => $request->title,
            'description' => $request->description,
            'status' => $request->status ?? $survey->status,
        ];
        if ($request->exists('assistant_id')) {
            $assistantId = $this->validatedAssistantId($request, 'assistant_id');
            if ($request->input('assistant_id') && ! $assistantId) {
                return response()->json(['message' => 'You cannot use that assistant.'], 403);
            }
            $payload['assistant_id'] = $assistantId;
        }
        if ($request->exists('take_assistant_id')) {
            $takeId = $this->validatedAssistantId($request, 'take_assistant_id');
            if ($request->input('take_assistant_id') && ! $takeId) {
                return response()->json(['message' => 'You cannot use that assistant.'], 403);
            }
            $payload['take_assistant_id'] = $takeId;
        }
        if ($request->exists('take_prompt')) {
            $payload['take_prompt'] = $request->input('take_prompt');
        }
        if ($request->exists('take_playbook_id')) {
            $payload['take_playbook_id'] = $request->input('take_playbook_id');
        }
        if ($request->exists('completion_playbook_id')) {
            $payload['completion_playbook_id'] = $request->input('completion_playbook_id');
        }
        if ($request->exists('call_prompt')) {
            $payload['call_prompt'] = $request->input('call_prompt');
        }
        if ($request->exists('completion_assistant_id')) {
            $completionId = $this->validatedAssistantId($request, 'completion_assistant_id');
            if ($request->input('completion_assistant_id') && ! $completionId) {
                return response()->json(['message' => 'You cannot use that assistant.'], 403);
            }
            $payload['completion_assistant_id'] = $completionId;
        }
        if ($request->exists('completion_prompt')) {
            $payload['completion_prompt'] = $request->input('completion_prompt');
        }

        $survey->update($payload);

        if (($payload['status'] ?? null) === 'draft') {
            $survey->campaigns()->where('status', 'active')->update(['status' => 'pending']);
        }

        $survey = $survey->fresh();
        $survey->load(['creator:id,name', 'assistant:id,name', 'takeAssistant:id,name', 'questions' => function ($query) {
            $query->orderBy('order');
        }]);

        return response()->json($this->presentSurvey($survey));
    }

    /**
     * Remove the specified survey from storage.
     */
    public function destroy(Survey $survey)
    {
        $this->authorize('delete', $survey);
        
        // Delete related questions, campaigns, etc. will be handled by cascade
        $survey->delete();

        return response()->json(null, 204);
    }

    /**
     * Bulk delete multiple surveys.
     */
    public function bulkDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'survey_ids' => 'required|array',
            'survey_ids.*' => 'exists:surveys,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $surveyIds = $request->survey_ids;
        $owned = Survey::query()->whereIn('id', $surveyIds);
        $user = $request->user();
        if (! $user?->isAdmin() && (int) $user?->id !== 1) {
            $owned->where('created_by', $user?->id);
        }
        if ($owned->count() !== count(array_unique($surveyIds))) {
            return response()->json(['message' => 'You can only delete surveys you own.'], 403);
        }

        // Start a database transaction
        DB::beginTransaction();
        
        try {
            // Get all campaigns for these surveys
            $campaigns = \App\Models\SurveyCampaign::whereIn('survey_id', $surveyIds)->get();
            $campaignIds = $campaigns->pluck('id')->toArray();
            
            // Delete survey answers first
            \App\Models\SurveyAnswer::whereIn('survey_campaign_id', $campaignIds)->delete();
            
            // Delete survey responses
            \App\Models\SurveyResponse::whereIn('survey_campaign_id', $campaignIds)->delete();
            
            // Delete survey contacts
            \App\Models\SurveyContact::whereIn('survey_campaign_id', $campaignIds)->delete();
            
            // Delete campaigns
            \App\Models\SurveyCampaign::whereIn('survey_id', $surveyIds)->delete();
            
            // Delete survey questions
            \App\Models\SurveyQuestion::whereIn('survey_id', $surveyIds)->delete();
            
            // Finally delete the surveys
            Survey::whereIn('id', $surveyIds)->delete();
            
            // Commit the transaction
            DB::commit();
            
            return response()->json(['message' => count($surveyIds) . ' surveys deleted successfully']);
        } catch (\Exception $e) {
            // Rollback the transaction on error
            DB::rollBack();
            return response()->json(['error' => 'Failed to delete surveys: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Get all questions for a survey.
     */
    public function getQuestions(Survey $survey)
    {
        $this->authorize('view', $survey);
        
        $questions = $survey->questions()->orderBy('order')->get();
        
        return response()->json($questions);
    }

    private function validatedAssistantId(Request $request, string $field = 'assistant_id'): ?int
    {
        $id = $request->input($field);
        if (! $id) {
            return null;
        }
        $assistant = \App\Models\Assistant::find($id);
        if (! $assistant || ! CatalogAccess::mayUseAssistant($request->user(), $assistant)) {
            return null;
        }

        return (int) $assistant->id;
    }

    private function presentSurvey(Survey $survey): Survey
    {
        $survey->loadMissing(['assistant:id,name', 'takeAssistant:id,name', 'completionAssistant:id,name', 'takePlaybook:id,name,slug', 'completionPlaybook:id,name,slug']);
        $call = $survey->resolveCallAssistant();
        $survey->setAttribute('call_assistant', $call ? [
            'id' => $call->id,
            'name' => $call->name,
        ] : null);
        $take = $survey->relationLoaded('takeAssistant') ? $survey->takeAssistant : $survey->takeAssistant()->first();
        $survey->setAttribute('take_assistant', $take ? [
            'id' => $take->id,
            'name' => $take->name,
        ] : null);
        $takePlaybook = $survey->relationLoaded('takePlaybook') ? $survey->takePlaybook : $survey->takePlaybook()->first();
        $survey->setAttribute('take_playbook', $takePlaybook ? [
            'id' => $takePlaybook->id,
            'name' => $takePlaybook->name,
            'slug' => $takePlaybook->slug,
        ] : null);
        $completionPlaybook = $survey->relationLoaded('completionPlaybook') ? $survey->completionPlaybook : $survey->completionPlaybook()->first();
        $survey->setAttribute('completion_playbook', $completionPlaybook ? [
            'id' => $completionPlaybook->id,
            'name' => $completionPlaybook->name,
            'slug' => $completionPlaybook->slug,
        ] : null);
        $completion = $survey->relationLoaded('completionAssistant') ? $survey->completionAssistant : $survey->completionAssistant()->first();
        $survey->setAttribute('completion_assistant', $completion ? [
            'id' => $completion->id,
            'name' => $completion->name,
        ] : null);

        return $survey;
    }
} 