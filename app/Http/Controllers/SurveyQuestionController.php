<?php

namespace App\Http\Controllers;

use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Support\SurveySkipLogic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SurveyQuestionController extends Controller
{
    /**
     * Store a newly created question in storage.
     */
    public function store(Request $request, Survey $survey)
    {
        $this->authorize('update', $survey);

        $validator = Validator::make($request->all(), [
            'question_text' => 'required|string',
            'question_type' => 'required|string',
            'options' => 'nullable|array',
            'required' => 'boolean',
            'order' => 'nullable|integer',
            'show_if_question_id' => 'nullable|integer',
            'show_if_answer' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $showIf = $this->resolvedShowIf($request, $survey);
        if ($showIf['error']) {
            return response()->json(['errors' => ['show_if_question_id' => [$showIf['error']]]], 422);
        }

        $maxOrder = $survey->questions()->max('order') ?? 0;

        $question = $survey->questions()->create([
            'question_text' => $request->question_text,
            'question_type' => $request->question_type,
            'options' => $request->options,
            'required' => $request->required ?? true,
            'order' => $request->order ?? ($maxOrder + 1),
            'show_if_question_id' => $showIf['question_id'],
            'show_if_answer' => $showIf['answer'],
        ]);

        return response()->json($question, 201);
    }

    /**
     * Update the specified question in storage.
     */
    public function update(Request $request, Survey $survey, SurveyQuestion $question)
    {
        $this->authorize('update', $question->survey);

        if ((int) $question->survey_id !== (int) $survey->id) {
            return response()->json(['message' => 'Question not found in this survey.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'question_text' => 'required|string',
            'question_type' => 'required|string',
            'options' => 'nullable|array',
            'required' => 'boolean',
            'order' => 'nullable|integer',
            'show_if_question_id' => 'nullable|integer',
            'show_if_answer' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $showIf = $this->resolvedShowIf($request, $survey, $question);
        if ($showIf['error']) {
            return response()->json(['errors' => ['show_if_question_id' => [$showIf['error']]]], 422);
        }

        $question->update([
            'question_text' => $request->question_text,
            'question_type' => $request->question_type,
            'options' => $request->options,
            'required' => $request->required ?? $question->required,
            'order' => $request->order ?? $question->order,
            'show_if_question_id' => $showIf['question_id'],
            'show_if_answer' => $showIf['answer'],
        ]);

        return response()->json($question);
    }

    /**
     * Remove the specified question from storage.
     */
    public function destroy(SurveyQuestion $question)
    {
        $this->authorize('update', $question->survey);
        
        $question->delete();

        // Reorder remaining questions
        $survey = $question->survey;
        $questions = $survey->questions()->orderBy('order')->get();
        
        foreach ($questions as $index => $q) {
            $q->update(['order' => $index + 1]);
        }

        return response()->json(null, 204);
    }

    /**
     * Update the order of questions.
     */
    public function updateOrder(Request $request, Survey $survey)
    {
        $this->authorize('update', $survey);

        $validator = Validator::make($request->all(), [
            'questions' => 'required|array',
            'questions.*.id' => 'required|integer|exists:survey_questions,id',
            'questions.*.order' => 'required|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        foreach ($request->questions as $item) {
            $question = SurveyQuestion::find($item['id']);
            
            // Verify question belongs to this survey
            if ($question->survey_id === $survey->id) {
                $question->update(['order' => $item['order']]);
            }
        }

        return response()->json(['message' => 'Question order updated successfully']);
    }

    private function resolvedShowIf(Request $request, Survey $survey, ?SurveyQuestion $current = null): array
    {
        $parentId = $request->input('show_if_question_id');
        if ($parentId === null || $parentId === '' || (int) $parentId === 0) {
            return ['question_id' => null, 'answer' => null, 'error' => null];
        }

        $questions = $survey->questions()->orderBy('order')->get();
        $error = SurveySkipLogic::conditionError(
            $questions,
            $parentId,
            $current?->id,
            $request->input('order', $current?->order)
        );
        if ($error) {
            return ['question_id' => null, 'answer' => null, 'error' => $error];
        }

        $answer = trim((string) $request->input('show_if_answer', ''));

        return [
            'question_id' => (int) $parentId,
            'answer' => $answer !== '' ? $answer : null,
            'error' => null,
        ];
    }
}
