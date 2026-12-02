<?php

namespace App\Services\Executors;

use App\Http\Controllers\SurveyCampaignController;
use App\Models\Survey;
use App\Models\SurveyQuestion;
use App\Models\SurveyCampaign;
use App\Models\SurveyContact;
use App\Models\Contact;
use App\Models\SurveyAnswer;
use App\Models\SurveyResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Exception;
use App\Models\ContactGroup;
use App\Models\User;
use App\Services\Twilio;
use App\Support\SurveyProgress;
use App\Support\SurveySkipLogic;

class SurveyExecutor
{

    private $conversation;
    private $user;

    public function __construct($user = null)
    {
        $this->user = $user;
    }


  


    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    private function makeCampaign(Survey $survey, array $attrs): SurveyCampaign
    {
        return SurveyCampaign::create(array_merge($survey->campaignCompletionDefaults(), $attrs));
    }

    private function takingContext(array $arguments): array
    {
        $state = is_array($this->conversation?->path_state) ? $this->conversation->path_state : [];

        return [
            'campaign_id' => $arguments['campaign_id'] ?? $state['campaign_id'] ?? null,
            'contact_id' => $arguments['contact_id'] ?? $state['contact_id'] ?? null,
            'campaign_contact_id' => $arguments['campaign_contact_id'] ?? $state['campaign_contact_id'] ?? null,
            'response_id' => $arguments['response_id'] ?? $state['response_id'] ?? null,
            'survey_id' => $arguments['survey_id'] ?? $state['survey_id'] ?? null,
        ];
    }

    private function resolvedShowIf(Survey $survey, array $arguments, ?SurveyQuestion $current = null): array
    {
        $parentId = $arguments['show_if_question_id'] ?? null;
        if ($parentId === null || $parentId === '' || (int) $parentId === 0) {
            return ['question_id' => null, 'answer' => null, 'error' => null];
        }

        $questions = $survey->questions()->orderBy('order')->get();
        $error = SurveySkipLogic::conditionError(
            $questions,
            $parentId,
            $current?->id,
            $arguments['order'] ?? $current?->order
        );
        if ($error) {
            return ['question_id' => null, 'answer' => null, 'error' => $error];
        }

        $answer = trim((string) ($arguments['show_if_answer'] ?? ''));

        return [
            'question_id' => (int) $parentId,
            'answer' => $answer !== '' ? $answer : null,
            'error' => null,
        ];
    }

    private function findCampaignSurveyContact($campaignId, $contactId, $surveyContactId = null): ?SurveyContact
    {
        if ($surveyContactId) {
            $row = SurveyContact::find($surveyContactId);
            if ($row && (! $campaignId || (int) $row->survey_campaign_id === (int) $campaignId)) {
                return $row;
            }
        }
        if (! $campaignId || ! $contactId) {
            return null;
        }

        return SurveyContact::query()
            ->where('survey_campaign_id', $campaignId)
            ->whereHas('contactGroup', fn ($q) => $q->where('contact_id', $contactId))
            ->first();
    }






    /**
     * List all surveys for the authenticated user.
     */
    public function survey_list($arguments)
    {
        try {
            $status = $arguments['status'] ?? 'all';
            $surveys = Survey::query()->when($status !== 'all', function ($query) use ($status) {
                return $query->where('status', $status);
            })->when($this->user && ! $this->user->isAdmin() && (int) $this->user->id !== 1, function ($query) {
                return $query->where('created_by', $this->user->id);
            })->get();
            
            return ['success' => true, 'data' => $surveys];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function surveys_list($arguments)
    {
        return $this->survey_list($arguments ?? []);
    }

    /**
     * Create a new survey.
     */
    public function survey_create($arguments)
    {
        $validator = Validator::make($arguments, [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:draft,active,archived',
        ]);

        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }

        try {
            $survey = Survey::create([
                'title' => $arguments['title'],
                'description' => $arguments['description'] ?? null,
                'status' => $arguments['status'] ?? 'draft',
                'created_by' => $this->user->id,
                'assistant_id' => Survey::defaultCallAssistant()?->id,
            ]);

            return ['success' => true, 'data' => $survey];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get a specific survey's details.
     */
    public function survey_get($arguments)
    {
        $surveyId = $arguments['survey_id'] ?? null;
        
        if (!$surveyId) {
            return ['success' => false, 'error' => 'Survey ID is required'];
        }

        try {
            $survey = Survey::with(['creator:id,name', 'questions' => function($query) {
                $query->orderBy('order');
            }])->find($surveyId);

            if (!$survey) {
                return ['success' => false, 'error' => 'Survey not found'];
            }
            if ($denied = $this->denyForeignSurvey($survey)) {
                return $denied;
            }

            if($this->conversation){

                $path_state = $this->conversation->path_state;

                $path_state['survey_info'] = $survey;

                $this->conversation->path_state = $path_state;

                $this->conversation->save();

            }

            return ['success' => true, 'data' => array_merge(
                $survey->toArray(),
                [
                    'questions' => $survey->questions->toArray(),
                    'navigate' => '/surveys/'.$survey->id,
                ]
            )];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Update a survey.
     */
    public function survey_update($arguments)
    {
        if (isset($arguments['survey_data']) && is_array($arguments['survey_data'])) {
            $arguments = array_merge($arguments['survey_data'], $arguments);
            unset($arguments['survey_data']);
        }
        if (! isset($arguments['title']) || trim((string) $arguments['title']) === '') {
            $arguments['title'] = $arguments['survey_title'] ?? $arguments['name'] ?? null;
        }

        $surveyId = $arguments['survey_id'] ?? null;
        
        if (!$surveyId) {
            return ['success' => false, 'error' => 'Survey ID is required'];
        }

        $validator = Validator::make($arguments, [
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:draft,active,archived',
            'call_prompt' => 'nullable|string',
            'take_assistant_id' => 'nullable|integer',
            'take_prompt' => 'nullable|string',
            'completion_assistant_id' => 'nullable|integer',
            'completion_prompt' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }

        try {
            $survey = Survey::find($surveyId);
            
            if (!$survey) {
                return ['success' => false, 'error' => 'Survey not found'];
            }
            if ($denied = $this->denyForeignSurvey($survey)) {
                return $denied;
            }

            $payload = [];
            if (isset($arguments['title']) && trim((string) $arguments['title']) !== '') {
                $payload['title'] = trim($arguments['title']);
            }
            if (array_key_exists('description', $arguments)) {
                $payload['description'] = $arguments['description'];
            }
            if (! empty($arguments['status'])) {
                $payload['status'] = $arguments['status'];
            }
            foreach (['call_prompt', 'take_assistant_id', 'take_prompt', 'completion_assistant_id', 'completion_prompt'] as $field) {
                if (array_key_exists($field, $arguments)) {
                    $payload[$field] = $arguments[$field] === '' ? null : $arguments[$field];
                }
            }
            if ($payload) {
                $survey->update($payload);
                $survey->refresh();
            }

            return ['success' => true, 'data' => $survey];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Delete a survey.
     */
    public function survey_delete($arguments)
    {
        $surveyId = $arguments['survey_id'] ?? null;
        
        if (!$surveyId) {
            return ['success' => false, 'error' => 'Survey ID is required'];
        }

        try {
            $survey = Survey::find($surveyId);
            
            if (!$survey) {
                return ['success' => false, 'error' => 'Survey not found'];
            }
            if ($denied = $this->denyForeignSurvey($survey)) {
                return $denied;
            }

            $survey->delete();
            return ['success' => true, 'message' => 'Survey deleted successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Add a question to a survey.
     */
    public function survey_question_create($arguments)
    {
        $surveyId = $arguments['survey_id'] ?? null;
        
        if (!$surveyId) {
            return ['success' => false, 'error' => 'Survey ID is required'];
        }

        $validator = Validator::make($arguments, [
            'question_text' => 'required|string',
            'question_type' => 'required|string',
            'options' => 'nullable',
            'required' => 'boolean',
            'order' => 'nullable|integer',
            'show_if_question_id' => 'nullable|integer',
            'show_if_answer' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }

        try {
            $survey = Survey::find($surveyId);
            
            if (!$survey) {
                return ['success' => false, 'error' => 'Survey not found'];
            }
            if ($denied = $this->denyForeignSurvey($survey)) {
                return $denied;
            }

            $maxOrder = $survey->questions()->max('order') ?? 0;

            $options = \App\Support\SurveyQuestionTypes::parseOptions($arguments['options'] ?? null);
            $showIf = $this->resolvedShowIf($survey, $arguments);

            if ($showIf['error']) {
                return ['success' => false, 'error' => $showIf['error']];
            }

            $question = $survey->questions()->create([
                'question_text' => $arguments['question_text'],
                'question_type' => $arguments['question_type'],
                'options' => $options,
                'required' => $arguments['required'] ?? true,
                'order' => $arguments['order'] ?? ($maxOrder + 1),
                'show_if_question_id' => $showIf['question_id'],
                'show_if_answer' => $showIf['answer'],
            ]);

            return ['success' => true, 'data' => $question];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Update a survey question.
     */
    public function survey_question_update($arguments)
    {
        $questionId = $arguments['question_id'] ?? null;
        
        if (!$questionId) {
            return ['success' => false, 'error' => 'Question ID is required'];
        }

        $validator = Validator::make($arguments, [
            'question_text' => 'required|string',
            'question_type' => 'required|string',
            'options' => 'nullable',
            'required' => 'boolean',
            'order' => 'nullable|integer',
            'show_if_question_id' => 'nullable|integer',
            'show_if_answer' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }

        try {
            $question = SurveyQuestion::find($questionId);
            
            if (!$question) {
                return ['success' => false, 'error' => 'Question not found'];
            }

            $options = array_key_exists('options', $arguments)
                ? \App\Support\SurveyQuestionTypes::parseOptions($arguments['options'])
                : $question->options;

            $showIfQuestionId = $question->show_if_question_id;
            $showIfAnswer = $question->show_if_answer;
            if (array_key_exists('show_if_question_id', $arguments) || array_key_exists('show_if_answer', $arguments)) {
                $showIf = $this->resolvedShowIf($question->survey, $arguments, $question);
                if ($showIf['error']) {
                    return ['success' => false, 'error' => $showIf['error']];
                }
                $showIfQuestionId = $showIf['question_id'];
                $showIfAnswer = $showIf['answer'];
            }

            $question->update([
                'question_text' => $arguments['question_text'],
                'question_type' => $arguments['question_type'],
                'options' => $options,
                'required' => $arguments['required'] ?? $question->required,
                'order' => $arguments['order'] ?? $question->order,
                'show_if_question_id' => $showIfQuestionId,
                'show_if_answer' => $showIfAnswer,
            ]);

            return ['success' => true, 'data' => $question];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Delete a survey question.
     */
    public function survey_question_delete($arguments)
    {
        $questionId = $arguments['question_id'] ?? null;
        
        if (!$questionId) {
            return ['success' => false, 'error' => 'Question ID is required'];
        }

        try {
            $question = SurveyQuestion::find($questionId);
            
            if (!$question) {
                return ['success' => false, 'error' => 'Question not found'];
            }

            $survey = $question->survey;
            $question->delete();

            // Reorder remaining questions
            $questions = $survey->questions()->orderBy('order')->get();
            foreach ($questions as $index => $q) {
                $q->update(['order' => $index + 1]);
            }

            return ['success' => true, 'message' => 'Question deleted successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Update question order in a survey.
     */
    public function survey_question_order_update($arguments)
    {
        $surveyId = $arguments['survey_id'] ?? null;
        $questions = $arguments['questions'] ?? null;
        
        if (!$surveyId || !$questions) {
            return ['success' => false, 'error' => 'Survey ID and questions string are required'];
        }

        // Try to parse questions string as JSON
        if (is_string($questions)) {
            $questions = json_decode($questions, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return ['success' => false, 'error' => 'Questions must be a valid JSON string'];
            }
        }

        $validator = Validator::make(['questions' => $questions], [
            'questions' => 'required|array',
            'questions.*.id' => 'required|integer|exists:survey_questions,id',
            'questions.*.order' => 'required|integer|min:0',
        ]);

        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }

        try {
            foreach ($questions as $item) {
                $question = SurveyQuestion::find($item['id']);
                if ($question->survey_id == $surveyId) {
                    $question->update(['order' => $item['order']]);
                }
            }

            return ['success' => true, 'message' => 'Question order updated successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * List campaigns for a survey.
     */
    public function survey_campaign_list($arguments)
    {
        $surveyId = $arguments['survey_id'] ?? null;
        
        if (!$surveyId) {
            return ['success' => false, 'error' => 'Survey ID is required'];
        }

        try {
            $campaigns = SurveyCampaign::where('survey_id', $surveyId)
                ->with('creator:id,name')
                ->withCount('surveyContacts')
                ->when(!empty($arguments['kind']), function ($query) use ($arguments) {
                    return $query->where('kind', $arguments['kind']);
                })
                ->orderBy('created_at', 'desc')
                ->get();

            return ['success' => true, 'data' => $campaigns];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Create a new campaign.
     */
    public function survey_campaign_create($arguments)
    {
        $surveyId = $arguments['survey_id'] ?? null;

        if(!$this->user && !Auth::user())
        {
            return ['success' => false, 'error' => 'User is required'];
        }
        
        if (!$surveyId) {
            return ['success' => false, 'error' => 'Survey ID is required'];
        }

        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'nullable|in:pending,active,completed',
            'kind' => 'nullable|in:campaign,oneshot',
            'invite_channel' => 'nullable|in:email,sms,phone',
        ]);

        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }

        $survey = Survey::find($surveyId);
        if (!$survey) {
            return ['success' => false, 'error' => 'Survey not found'];
        }
        if ($denied = $this->denyForeignSurvey($survey)) {
            return $denied;
        }

        try {
            $campaign = $this->makeCampaign($survey, [
                'survey_id' => $survey->id,
                'name' => $arguments['name'],
                'description' => $arguments['description'] ?? null,
                'start_date' => $arguments['start_date'] ?? null,
                'end_date' => $arguments['end_date'] ?? null,
                'status' => $arguments['status'] ?? 'pending',
                'kind' => $arguments['kind'] ?? 'campaign',
                'invite_channel' => $arguments['invite_channel'] ?? null,
                'created_by' => $this->actorUser()->id,
            ]);

            return ['success' => true, 'data' => $campaign];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get campaign details.
     */
    public function survey_campaign_get($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        
        if (!$campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        try {
            $campaign = SurveyCampaign::with(['creator:id,name', 'survey:id,title'])
                ->find($campaignId);

            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            return ['success' => true, 'data' => $campaign];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Update a campaign.
     */
    public function survey_campaign_update($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        
        if (!$campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        $validator = Validator::make($arguments, [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'nullable|in:pending,active,completed',
            'kind' => 'nullable|in:campaign,oneshot',
            'take_assistant_id' => 'nullable|integer',
            'take_prompt' => 'nullable|string',
            'completion_assistant_id' => 'nullable|integer',
            'completion_prompt' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }

        try {
            $campaign = SurveyCampaign::find($campaignId);
            
            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            $wasComplete = $campaign->status === 'completed';
            $payload = [
                'name' => $arguments['name'],
                'description' => $arguments['description'] ?? $campaign->description,
                'start_date' => $arguments['start_date'] ?? $campaign->start_date,
                'end_date' => $arguments['end_date'] ?? $campaign->end_date,
                'status' => $arguments['status'] ?? $campaign->status,
                'kind' => $arguments['kind'] ?? $campaign->kind,
            ];
            if (array_key_exists('completion_assistant_id', $arguments)) {
                $payload['completion_assistant_id'] = $arguments['completion_assistant_id'] ?: null;
            }
            if (array_key_exists('completion_prompt', $arguments)) {
                $payload['completion_prompt'] = $arguments['completion_prompt'];
            }
            if (array_key_exists('take_assistant_id', $arguments)) {
                $payload['take_assistant_id'] = $arguments['take_assistant_id'] ?: null;
            }
            if (array_key_exists('take_prompt', $arguments)) {
                $payload['take_prompt'] = $arguments['take_prompt'];
            }
            $campaign->update($payload);

            if (! $wasComplete && $campaign->status === 'completed') {
                app(\App\Services\SurveyCampaignCompletionService::class)->queue($campaign);
            }

            return ['success' => true, 'data' => $campaign];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Delete a campaign.
     */
    public function survey_campaign_delete($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        
        if (!$campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        try {
            $campaign = SurveyCampaign::find($campaignId);
            
            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            $campaign->delete();
            return ['success' => true, 'message' => 'Campaign deleted successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get campaign contacts.
     */
    public function survey_campaign_contacts_get($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        
        if (!$campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        try {
            $contacts = SurveyContact::where('survey_campaign_id', $campaignId)
                ->with(['contactGroup.contact:id,email,phone,opt_in_at'])
                ->get()
                ->map(fn (SurveyContact $row) => $this->flattenSurveyContact($row))
                ->values();

            return ['success' => true, 'data' => $contacts];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Add contacts to a campaign.
     */
    public function survey_campaign_contacts_add($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        $contactIds = $this->parseContactIds($arguments['contact_ids'] ?? []);
        $email = $arguments['email'] ?? null;
        $phone = $arguments['phone'] ?? null;
        $name = $arguments['name'] ?? null;
        $allDirectory = $this->truthy($arguments['all_directory_contacts'] ?? false);

        if (!$campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        try {
            $user = $this->actorUser();
            $campaign = SurveyCampaign::findOrFail($campaignId);
            $addedContacts = [];
            $errors = [];

            if ($allDirectory) {
                $directoryIds = $this->userContactsQuery($user)->orderBy('id')->limit(500)->pluck('id')->all();
                $contactIds = array_values(array_unique(array_merge($contactIds, array_map('intval', $directoryIds))));
            }

            foreach ($contactIds as $contactId) {
                $contact = Contact::find($contactId);
                if (!$contact) {
                    $errors[] = "Contact {$contactId} not found";
                    continue;
                }
                $addedContacts[] = $this->addContactToCampaign($campaign, $contact, $user, $name);
            }

            if ($email || $phone) {
                $contact = $this->findOrCreateUserContact($user, $email, $phone, $name);
                $addedContacts[] = $this->addContactToCampaign($campaign, $contact, $user, $name);
            }

            if (empty($contactIds) && !$email && !$phone) {
                return ['success' => false, 'error' => 'Provide contact_ids, email, phone, or all_directory_contacts'];
            }

            return [
                'success' => true,
                'data' => array_map(fn (SurveyContact $row) => $this->flattenSurveyContact($row->load('contactGroup.contact')), $addedContacts),
                'errors' => $errors,
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Remove a contact from a campaign.
     */
    public function survey_campaign_contact_remove($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        $contactId = $arguments['contact_id'] ?? null;
        
        if (!$campaignId || !$contactId) {
            return ['success' => false, 'error' => 'Campaign ID and Contact ID are required'];
        }

        try {
            $surveyContact = SurveyContact::where('survey_campaign_id', $campaignId)
                ->where('id', $contactId)
                ->first();

            if (!$surveyContact) {
                return ['success' => false, 'error' => 'Contact not found in this campaign'];
            }

            $surveyContact->delete();
            return ['success' => true, 'message' => 'Contact removed from campaign successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get the survey associated with a campaign.
     */
    public function survey_campaign_survey_get($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        
        if (!$campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        try {
            $campaign = SurveyCampaign::with('survey.questions')->find($campaignId);
            
            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            if (!$campaign->survey) {
                return ['success' => false, 'error' => 'No survey associated with this campaign'];
            }

            return ['success' => true, 'data' => $campaign->survey];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Start taking a survey.
     */
    public function survey_start($arguments)
    {
        try {
            $campaignContactId = $arguments['campaign_contact_id'] ?? null;
            $campaignId = $arguments['campaign_id'] ?? null;
            $surveyId = $arguments['survey_id'] ?? null;
            $contactId = $arguments['contact_id'] ?? null;

            $surveyContact = null;
            $campaign = null;
            $survey = null;
            $contact = null;

            if ($campaignContactId) {
                $surveyContact = SurveyContact::with('contact')->find($campaignContactId);
                if (! $surveyContact) {
                    return ['success' => false, 'error' => 'Survey contact not found'];
                }
                $campaign = SurveyCampaign::find($surveyContact->survey_campaign_id);
                $survey = $campaign?->survey ?: Survey::find($campaign?->survey_id);
            } elseif ($campaignId && $contactId) {
                $campaign = SurveyCampaign::find($campaignId);
                $contact = Contact::find($contactId);
                if (! $campaign || ! $contact) {
                    return ['success' => false, 'error' => 'Campaign and contact are required'];
                }
                $survey = $campaign->survey ?: Survey::find($campaign->survey_id);
                $owner = $this->user ?: User::find($campaign->created_by);
                if (! $owner) {
                    return ['success' => false, 'error' => 'Could not attach this contact to the campaign'];
                }
                $surveyContact = $this->findCampaignSurveyContact($campaign->id, $contact->id)
                    ?: $this->addContactToCampaign($campaign, $contact, $owner);
            } elseif ($surveyId && $contactId) {
                $survey = Survey::find($surveyId);
                $contact = Contact::find($contactId);
                if (! $survey || ! $contact) {
                    return ['success' => false, 'error' => 'Survey and contact are required'];
                }
                $owner = $this->user ?: User::find($survey->created_by);
                if (! $owner) {
                    return ['success' => false, 'error' => 'Could not start this survey'];
                }
                $campaign = SurveyCampaign::query()
                    ->where('survey_id', $survey->id)
                    ->where('created_by', $owner->id)
                    ->whereIn('status', ['draft', 'pending', 'active'])
                    ->whereDoesntHave('surveyContacts')
                    ->latest('id')
                    ->first();
                if (! $campaign) {
                    $campaign = $this->makeCampaign($survey, [
                        'survey_id' => $survey->id,
                        'name' => 'Direct Survey - '.$survey->title,
                        'description' => 'Campaign created automatically for direct survey access',
                        'status' => 'active',
                        'created_by' => $owner->id,
                    ]);
                }
                $surveyContact = $this->addContactToCampaign($campaign, $contact, $owner);
            } else {
                return ['success' => false, 'error' => 'Provide campaign_contact_id, or campaign_id and contact_id, or survey_id and contact_id'];
            }

            if (! $campaign || ! $survey || ! $surveyContact) {
                return ['success' => false, 'error' => 'Could not start the survey'];
            }

            $resolvedContactId = $contact?->id
                ?: $surveyContact->contact?->id
                ?: $surveyContact->contactGroup?->contact_id;

            $state = is_array($this->conversation?->path_state) ? $this->conversation->path_state : [];
            $response = ! empty($state['response_id']) ? SurveyResponse::find($state['response_id']) : null;
            if (! $response || (int) $response->survey_contact_id !== (int) $surveyContact->id) {
                $response = SurveyProgress::responseFor($surveyContact, true);
            }
            if ($response->completed_at) {
                return ['success' => false, 'error' => 'This contact already completed the survey'];
            }
            if (! $response->started_at) {
                $response->started_at = now();
                $response->save();
            }

            $surveyContact->update(['status' => 'in_progress']);

            if ($this->conversation) {
                $pathState = is_array($this->conversation->path_state) ? $this->conversation->path_state : [];
                $pathState['survey_id'] = $survey->id;
                $pathState['campaign_id'] = $campaign->id;
                $pathState['response_id'] = $response->id;
                $pathState['contact_id'] = $resolvedContactId;
                $pathState['campaign_contact_id'] = $surveyContact->id;
                $this->conversation->path_state = $pathState;
                $this->conversation->save();
            }

            return [
                'success' => true,
                'message' => 'Survey started successfully',
                'data' => [
                    'response_id' => $response->id,
                    'campaign_id' => $campaign->id,
                    'survey_id' => $survey->id,
                    'contact_id' => $resolvedContactId,
                ],
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get the next question in the survey.
     */
    public function survey_question_next($arguments)
    {
        $ctx = $this->takingContext($arguments);
        $campaignId = $ctx['campaign_id'];
        $contactId = $ctx['contact_id'];
        
        if (!$campaignId || !$contactId) {
            return ['success' => false, 'error' => 'Campaign ID and Contact ID are required'];
        }

        try {
            $campaign = SurveyCampaign::with('survey.questions')->find($campaignId);
            
            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            $surveyContact = $this->findCampaignSurveyContact($campaignId, $contactId, $ctx['campaign_contact_id']);
            $responseQuery = SurveyResponse::where('survey_campaign_id', $campaignId)
                ->whereNull('completed_at');
            if ($ctx['response_id']) {
                $responseQuery->where('id', $ctx['response_id']);
            } elseif ($surveyContact) {
                $responseQuery->where('survey_contact_id', $surveyContact->id);
            }
            $response = $responseQuery->latest()->first();

            $answerRows = $response
                ? SurveyAnswer::where('survey_response_id', $response->id)->get()
                : collect();
            $answeredQuestionIds = $answerRows
                ->pluck('survey_question_id')
                ->filter()
                ->merge($answerRows->pluck('question_id'))
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->all();
            $answerMap = SurveySkipLogic::mapFromAnswerModels($answerRows);
            $questions = $campaign->survey->questions->sortBy('order')->values();

            $nextQuestion = $questions->first(function ($question) use ($answeredQuestionIds, $questions, $answerMap) {
                if (in_array((int) $question->id, $answeredQuestionIds, true)) {
                    return false;
                }

                return SurveySkipLogic::isShown($question, $questions, $answerMap);
            });

            if (!$nextQuestion) {
                return ['success' => false, 'error' => 'No more questions available'];
            }

            $data = $nextQuestion->toArray();
            $interview = $nextQuestion->interviewMeta();
            if ($interview) {
                $data['interview'] = $interview;
            }
            if (\App\Support\SurveyQuestionTypes::hasOtherOption($nextQuestion->options)) {
                $data['other'] = 'Other needs the actual answer too. Submit it as Other: and their words, for example Other: chicken noodle soup.';
            }

            return ['success' => true, 'data' => $data];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Submit an answer to a survey question.
     */
    public function survey_answer_submit($arguments)
    {
        $ctx = $this->takingContext($arguments);
        $campaignId = $ctx['campaign_id'];
        $contactId = $ctx['contact_id'];
        $questionId = $arguments['question_id'] ?? null;
        $answer = $arguments['answer'] ?? null;
        
        if (!$campaignId || !$contactId || !$questionId || $answer === null) {
            return ['success' => false, 'error' => 'Campaign ID, Contact ID, Question ID, and Answer are required'];
        }

        try {
            $campaign = SurveyCampaign::with('survey.questions')->find($campaignId);
            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            $question = $campaign->survey->questions->find($questionId);
            if (!$question) {
                return ['success' => false, 'error' => 'Question not found in this survey'];
            }

            $surveyContact = $this->findCampaignSurveyContact($campaignId, $contactId, $ctx['campaign_contact_id']);

            if (!$surveyContact) {
                return ['success' => false, 'error' => 'Contact '.$contactId.' is not on campaign '.$campaignId.'. Add them with survey_campaign_contacts_add, then call survey_start with that campaign_id and contact_id.'];
            }

            $surveyResponse = SurveyResponse::where('survey_campaign_id', $campaignId)
                ->where('survey_contact_id', $surveyContact->id)
                ->where('completed_at', null)
                ->latest()
                ->first();
            if (!$surveyResponse && $ctx['response_id']) {
                $surveyResponse = SurveyResponse::find($ctx['response_id']);
            }

            if (!$surveyResponse) {
                return ['success' => false, 'error' => 'No active survey response found'];
            }

            $answerData = null;
            $answerText = null;
            $isInterview = \App\Support\SurveyQuestionTypes::isInterview($question->question_type);

            if ($isInterview) {
                if (is_array($answer)) {
                    $answerData = $answer;
                    $answerText = \App\Support\SurveyQuestionTypes::answerText($answerData);
                } else {
                    $answerText = (string) $answer;
                    $decoded = json_decode($answerText, true);
                    $answerData = is_array($decoded)
                        ? $decoded
                        : ['mode' => $question->question_type, 'summary' => $answerText];
                    $answerText = \App\Support\SurveyQuestionTypes::answerText($answerData, $answerText);
                }
            } elseif (is_string($answer)) {
                $other = \App\Support\SurveyQuestionTypes::otherText($question->options, $answer);
                if ($other && in_array($question->question_type, ['single_choice', 'multiple_choice'], true)) {
                    $answerText = $other;
                    $detail = preg_replace('/^Other:\s*/', '', $other);
                    $answerData = ['choice' => 'Other', 'other' => $detail === 'Other' ? '' : $detail];
                } else {
                    $jsonAnswer = json_decode($answer, true);
                    if (json_last_error() === JSON_ERROR_NONE && ! is_numeric($answer)) {
                        $answerData = $jsonAnswer;
                        $answerText = \App\Support\SurveyQuestionTypes::answerText($answerData, $answer);
                    } elseif ($question->question_type === 'multiple_choice' && str_contains($answer, ',')) {
                        $answerData = array_map('trim', explode(',', $answer));
                        $answerText = $answer;
                    } else {
                        $answerText = $answer;
                    }
                }
            } elseif (is_array($answer)) {
                $answerData = $answer;
                $answerText = \App\Support\SurveyQuestionTypes::answerText($answerData);
            }


            
            // Create or update the answer
            SurveyAnswer::updateOrCreate(
                [
                    'survey_response_id' => $surveyResponse->id,
                    'question_id' => $questionId
                ],
                [
                    'survey_campaign_id' => $campaignId,
                    'survey_question_id' => $questionId,
                    'answer_text' => $answerText,
                    'answer_data' => $answerData
                ]
            );

            return ['success' => true, 'message' => 'Answer submitted successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get the progress of a survey for a contact.
     */
    public function survey_progress_get($arguments)
    {
        $ctx = $this->takingContext($arguments);
        $campaignId = $ctx['campaign_id'];
        $contactId = $ctx['contact_id'];
        
        if (!$campaignId || !$contactId) {
            return ['success' => false, 'error' => 'Campaign ID and Contact ID are required'];
        }

        try {
            $campaign = SurveyCampaign::with('survey.questions')->find($campaignId);
            
            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            $surveyContact = $this->findCampaignSurveyContact($campaignId, $contactId, $ctx['campaign_contact_id']);
            $responseQuery = SurveyResponse::where('survey_campaign_id', $campaignId);
            if ($ctx['response_id']) {
                $responseQuery->where('id', $ctx['response_id']);
            } elseif ($surveyContact) {
                $responseQuery->where('survey_contact_id', $surveyContact->id);
            }
            $response = $responseQuery->latest()->first();

            $answerRows = $response
                ? SurveyAnswer::where('survey_response_id', $response->id)->get()
                : collect();
            $answeredIds = $answerRows
                ->pluck('survey_question_id')
                ->filter()
                ->merge($answerRows->pluck('question_id'))
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->all();
            $answerMap = SurveySkipLogic::mapFromAnswerModels($answerRows);
            $questions = $campaign->survey->questions->sortBy('order')->values();
            $visible = SurveySkipLogic::visible($questions, $answerMap);
            $totalQuestions = $visible->count();
            $answeredQuestions = $visible->filter(fn ($question) => in_array((int) $question->id, $answeredIds, true))->count();

            $progress = $totalQuestions > 0 ? ($answeredQuestions / $totalQuestions) * 100 : 0;

            return [
                'success' => true,
                'data' => [
                    'total_questions' => $totalQuestions,
                    'answered_questions' => $answeredQuestions,
                    'progress_percentage' => $progress,
                    'answers' => $answerRows->map(fn ($answer) => [
                        'question_id' => (int) ($answer->survey_question_id ?: $answer->question_id),
                        'answer_text' => $answer->answer_text,
                        'answer_data' => $answer->answer_data,
                    ])->values(),
                ]
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Mark a survey as completed for a contact.
     */
    public function survey_complete($arguments)
    {
        $ctx = $this->takingContext($arguments);
        $campaignId = $ctx['campaign_id'];
        $contactId = $ctx['contact_id'];
        
        if (!$campaignId || !$contactId) {
            return ['success' => false, 'error' => 'Campaign ID and Contact ID are required'];
        }

        try {
            $surveyContact = $this->findCampaignSurveyContact($campaignId, $contactId, $ctx['campaign_contact_id']);

            if (!$surveyContact) {
                return ['success' => false, 'error' => 'Contact not found in this campaign'];
            }

            // Get the active survey response
            $surveyResponse = SurveyResponse::where('survey_campaign_id', $campaignId)
                ->where('survey_contact_id', $surveyContact->id)
                ->where('completed_at', null)
                ->latest()
                ->first();

            if (!$surveyResponse) {
                return ['success' => false, 'error' => 'No active survey response found'];
            }

            // Update survey response status to completed
            $surveyResponse->update([
                //'status' => 'completed',
                'completed_at' => now()
            ]);

            $surveyContact->update([
                'status' => 'completed',
                'completed_at' => $surveyContact->completed_at ?: now(),
            ]);

            $campaign = SurveyCampaign::find($campaignId);
            if ($campaign) {
                app(\App\Services\SurveyResponseCompletionService::class)->queue($surveyResponse->fresh());
                app(\App\Services\SurveyCampaignCompletionService::class)->syncStatus($campaign);
                app(\App\Services\SurveyCampaignCompletionService::class)->queue($campaign);
            }

            return ['success' => true, 'message' => 'Survey completed successfully'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Get the results of a survey for a campaign.
     */
    public function survey_results_get($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        
        if (!$campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        try {
            $campaign = SurveyCampaign::with('survey.questions')->find($campaignId);
            
            if (!$campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }

            $answers = SurveyAnswer::where('survey_campaign_id', $campaignId)
                ->with(['response.surveyContact.contactGroup.contact:id,email,phone'])
                ->get()
                ->groupBy(fn ($answer) => (int) ($answer->survey_question_id ?: $answer->question_id));

            $results = [];
            foreach ($campaign->survey->questions as $question) {
                $questionAnswers = $answers->get($question->id, collect());

                $results[] = [
                    'question_id' => $question->id,
                    'question_text' => $question->question_text,
                    'question_type' => $question->question_type,
                    'total_responses' => $questionAnswers->count(),
                    'answers' => $questionAnswers->map(function ($answer) {
                        $contact = $answer->response?->surveyContact?->contactGroup?->contact;
                        $name = $answer->response?->surveyContact?->contactGroup?->name;

                        return [
                            'contact' => $contact ? [
                                'id' => $contact->id,
                                'name' => $name,
                                'email' => $contact->email,
                            ] : null,
                            'answer_text' => $answer->answer_text,
                            'answer_data' => $answer->answer_data,
                            'created_at' => $answer->created_at,
                        ];
                    })->values(),
                ];
            }

            $contacts = SurveyContact::where('survey_campaign_id', $campaignId)->get(['id', 'status', 'completed_at']);

            return [
                'success' => true,
                'data' => $results,
                'contacts' => $contacts->map(fn ($row) => [
                    'id' => $row->id,
                    'status' => $row->status,
                    'completed_at' => optional($row->completed_at)->toIso8601String(),
                ])->values(),
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * List the given user's directory contacts (defaults to the acting user).
     */
    public function survey_user_contacts_list($arguments)
    {
        try {
            $owner = $this->contactOwner($arguments['user_id'] ?? null);
            $contacts = $this->userContactsQuery($owner)->orderBy('id')->limit(200)->get()
                ->map(fn (Contact $contact) => $this->flattenUserContact($contact))
                ->values();

            return ['success' => true, 'user_id' => $owner->id, 'data' => $contacts];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Search a user's directory contacts so they can be added to a campaign.
     */
    public function survey_user_contacts_search($arguments)
    {
        $term = trim((string) ($arguments['search_term'] ?? $arguments['q'] ?? ''));
        if ($term === '') {
            return ['success' => false, 'error' => 'search_term is required'];
        }

        try {
            $owner = $this->contactOwner($arguments['user_id'] ?? null);
            $type = $arguments['search_type'] ?? 'all';
            $query = $this->userContactsQuery($owner);

            if ($type === 'email') {
                $query->where('email', 'like', "%{$term}%");
            } elseif ($type === 'phone') {
                $query->where('phone', 'like', "%{$term}%");
            } elseif ($type === 'name') {
                $query->whereHas('contactGroups', function ($q) use ($term) {
                    $q->where('name', 'like', "%{$term}%");
                });
            } else {
                $query->where(function ($q) use ($term) {
                    $q->where('email', 'like', "%{$term}%")
                        ->orWhere('phone', 'like', "%{$term}%")
                        ->orWhereHas('contactGroups', function ($inner) use ($term) {
                            $inner->where('name', 'like', "%{$term}%");
                        });
                });
            }

            $contacts = $query->limit(50)->get()
                ->map(fn (Contact $contact) => $this->flattenUserContact($contact))
                ->values();

            return ['success' => true, 'user_id' => $owner->id, 'data' => $contacts];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Create (or attach) a contact in a user's directory so it can be added to a campaign.
     */
    public function survey_user_contacts_create($arguments)
    {
        $name = trim((string) ($arguments['name'] ?? ''));
        $email = isset($arguments['email']) ? trim((string) $arguments['email']) : null;
        $phone = isset($arguments['phone']) ? trim((string) $arguments['phone']) : null;
        $email = $email !== '' ? $email : null;
        $phone = $phone !== '' ? $phone : null;

        if ($name === '') {
            return ['success' => false, 'error' => 'name is required'];
        }
        if (!$email && !$phone) {
            return ['success' => false, 'error' => 'Provide email or phone'];
        }

        try {
            $owner = $this->contactOwner($arguments['user_id'] ?? null);
            $contact = $this->findOrCreateUserContact($owner, $email, $phone, $name);
            $created = $contact->wasRecentlyCreated;

            ContactGroup::where('contact_id', $contact->id)
                ->where('groupable_type', User::class)
                ->where('groupable_id', $owner->id)
                ->update(['name' => $name]);

            $contact = $this->userContactsQuery($owner)->where('id', $contact->id)->first() ?: $contact;

            return [
                'success' => true,
                'user_id' => $owner->id,
                'created' => $created,
                'data' => $this->flattenUserContact($contact),
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Send a survey to one person: creates a one-shot campaign, adds the contact, returns a take link.
     */
    public function survey_oneshot_send($arguments)
    {
        $surveyId = $arguments['survey_id'] ?? null;
        if (!$surveyId) {
            return ['success' => false, 'error' => 'Survey ID is required'];
        }

        try {
            $user = $this->actorUser();
            $survey = Survey::find($surveyId);
            if (!$survey) {
                return ['success' => false, 'error' => 'Survey not found'];
            }
            if ($denied = $this->denyForeignSurvey($survey)) {
                return $denied;
            }

            $contactIds = $this->parseContactIds($arguments['contact_id'] ?? $arguments['contact_ids'] ?? []);
            $email = $arguments['email'] ?? null;
            $phone = $arguments['phone'] ?? null;
            $name = $arguments['name'] ?? null;

            if ($contactIds) {
                $contact = Contact::find($contactIds[0]);
                if (!$contact) {
                    return ['success' => false, 'error' => 'Contact not found'];
                }
            } elseif ($email || $phone) {
                $contact = $this->findOrCreateUserContact($user, $email, $phone, $name);
            } else {
                return ['success' => false, 'error' => 'Provide contact_id, email, or phone'];
            }

            $label = $name
                ?: $contact->contactGroups()->where('groupable_type', User::class)->where('groupable_id', $user->id)->value('name')
                ?: $contact->email
                ?: $contact->phone
                ?: ('Contact #'.$contact->id);

            $campaign = $this->makeCampaign($survey, [
                'survey_id' => $survey->id,
                'name' => 'One-shot: '.$label,
                'description' => $arguments['description'] ?? 'Single-recipient survey send',
                'status' => 'active',
                'kind' => 'oneshot',
                'created_by' => $user->id,
            ]);

            if ($survey->status === 'draft') {
                $survey->update(['status' => 'active']);
            }

            $surveyContact = $this->addContactToCampaign($campaign, $contact, $user, $label);
            $invite = $this->sendTakeInvite($campaign->fresh('survey'), $surveyContact, ! empty($arguments['send_email']));

            return [
                'success' => true,
                'data' => [
                    'kind' => 'oneshot',
                    'campaign_id' => $campaign->id,
                    'campaign_name' => $campaign->name,
                    'survey_id' => $survey->id,
                    'survey_contact_id' => $surveyContact->id,
                    'contact' => $this->flattenSurveyContact($surveyContact->fresh()->load('contactGroup.contact')),
                    'url' => $invite['url'],
                    'emailed' => $invite['emailed'],
                ],
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Launch a campaign: publish the survey if needed, then email and/or call pending contacts.
     */
    public function survey_campaign_start($arguments)
    {
        $campaignId = $arguments['campaign_id'] ?? null;
        if (! $campaignId) {
            return ['success' => false, 'error' => 'Campaign ID is required'];
        }

        try {
            $campaign = SurveyCampaign::with('survey')->find($campaignId);
            if (! $campaign) {
                return ['success' => false, 'error' => 'Campaign not found'];
            }
            $survey = $campaign->survey ?: Survey::find($campaign->survey_id);
            if (! $survey) {
                return ['success' => false, 'error' => 'Survey not found'];
            }
            if ($survey->questions()->count() < 1) {
                return ['success' => false, 'error' => 'Add at least one question before starting this campaign'];
            }

            if ($survey->status === 'draft') {
                $survey->update(['status' => 'active']);
            }
            if ($campaign->status !== 'active') {
                $campaign->update(['status' => 'active']);
            }

            $channel = strtolower(trim((string) ($arguments['channel'] ?? $campaign->invite_channel ?? '')));
            if (! in_array($channel, ['email', 'sms', 'phone'], true)) {
                $channel = '';
            }

            if ($channel !== '') {
                $sendEmail = $channel === 'email' || $this->truthy($arguments['send_email'] ?? false);
                $sendSms = $channel === 'sms' || $this->truthy($arguments['send_sms'] ?? false);
                $sendPhone = $channel === 'phone' || $this->truthy($arguments['send_phone'] ?? false);
            } else {
                $sendEmail = array_key_exists('send_email', $arguments)
                    ? $this->truthy($arguments['send_email'])
                    : true;
                $sendSms = $this->truthy($arguments['send_sms'] ?? false);
                $sendPhone = array_key_exists('send_phone', $arguments)
                    ? $this->truthy($arguments['send_phone'])
                    : false;
            }
            $style = strtolower(trim((string) ($arguments['style'] ?? 'casual')));
            if (! in_array($style, ['casual', 'formal'], true)) {
                $style = 'casual';
            }

            if (! $sendEmail && ! $sendSms && ! $sendPhone) {
                return ['success' => false, 'error' => 'Set channel to email, sms, or phone'];
            }
            if ($sendPhone && ! $survey->resolveCallAssistant()) {
                return ['success' => false, 'error' => 'Pick a survey call assistant on the survey page before calling contacts'];
            }

            $pending = SurveyContact::query()
                ->where('survey_campaign_id', $campaign->id)
                ->where('status', 'pending')
                ->with(['contactGroup.contact'])
                ->get();

            if ($pending->isEmpty()) {
                return [
                    'success' => true,
                    'data' => [
                        'campaign_id' => $campaign->id,
                        'survey_id' => $survey->id,
                        'survey_published' => $survey->status === 'active',
                        'sent' => [],
                        'skipped' => [],
                        'message' => 'Campaign is active, but there are no pending contacts to send to.',
                    ],
                ];
            }

            $sent = [];
            $skipped = [];
            foreach ($pending as $surveyContact) {
                $row = $this->flattenSurveyContact($surveyContact);
                $errors = [];
                $emailed = false;
                $smsed = false;
                $called = false;

                if ($sendEmail) {
                    $invite = $this->sendTakeInvite($campaign, $surveyContact, true);
                    $row['url'] = $invite['url'];
                    $emailed = $invite['emailed'];
                    $row['emailed'] = $emailed;
                    if (! $emailed) {
                        $errors[] = $invite['error'] ?: 'No email address';
                    }
                } else {
                    $row['emailed'] = false;
                }

                if ($sendSms) {
                    $sms = $this->sendTakeSms($campaign, $surveyContact, $row['url'] ?? null);
                    $row['url'] = $sms['url'];
                    $smsed = $sms['smsed'];
                    $row['smsed'] = $smsed;
                    if (! $sms['smsed']) {
                        $errors[] = $sms['error'] ?: 'SMS failed';
                    }
                } else {
                    $row['smsed'] = false;
                }

                if ($sendPhone) {
                    $call = $this->startCampaignCall($campaign, $surveyContact, $style);
                    $called = $call['called'];
                    $row['called'] = $called;
                    $row['call_sid'] = $call['call_sid'] ?? null;
                    $row['conversation_id'] = $call['conversation_id'] ?? null;
                    if (! $called) {
                        $errors[] = $call['error'] ?: 'Call failed';
                    }
                } else {
                    $row['called'] = false;
                }

                $row = array_merge($row, $this->flattenSurveyContact($surveyContact->fresh()->load('contactGroup.contact')));
                if ($emailed || $smsed || $called) {
                    if ($errors) {
                        $row['warnings'] = $errors;
                    }
                    $sent[] = $row;
                } else {
                    $row['error'] = implode('; ', $errors) ?: 'Nothing sent';
                    $skipped[] = $row;
                }
            }

            return [
                'success' => true,
                'data' => [
                    'campaign_id' => $campaign->id,
                    'campaign_name' => $campaign->name,
                    'survey_id' => $survey->id,
                    'survey_published' => true,
                    'sent' => $sent,
                    'skipped' => $skipped,
                ],
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    private function actorUser(): User
    {
        $user = $this->user ?: Auth::user();
        if (!$user) {
            throw new Exception('User is required');
        }

        return $user;
    }

    private function contactOwner($userId): User
    {
        $actor = $this->actorUser();
        if (!$userId || (int) $userId === (int) $actor->id) {
            return $actor;
        }
        if (!($actor->isAdmin() || (int) $actor->id === 1)) {
            throw new Exception('Only admins can search another user\'s contacts');
        }
        $owner = User::find($userId);
        if (!$owner) {
            throw new Exception('User not found');
        }

        return $owner;
    }

    private function userContactsQuery(User $owner)
    {
        return Contact::whereHas('contactGroups', function ($query) use ($owner) {
            $query->where('groupable_type', User::class)
                ->where('groupable_id', $owner->id)
                ->where('type', '!=', 'deleted');
        })->with(['contactGroups' => function ($query) use ($owner) {
            $query->where('groupable_type', User::class)
                ->where('groupable_id', $owner->id);
        }]);
    }

    private function flattenUserContact(Contact $contact): array
    {
        $group = $contact->contactGroups->first();

        return [
            'contact_id' => $contact->id,
            'name' => $group?->name ?: $contact->email ?: $contact->phone,
            'email' => $contact->email,
            'phone' => $contact->phone,
        ];
    }

    private function flattenSurveyContact(SurveyContact $row): array
    {
        $group = $row->contactGroup;
        $contact = $group?->contact;

        return [
            'survey_contact_id' => $row->id,
            'contact_id' => $contact?->id ?: $group?->contact_id,
            'name' => $group?->name ?: $contact?->email ?: $contact?->phone,
            'email' => $contact?->email,
            'phone' => $contact?->phone,
            'status' => $row->status,
            'invite_channel' => $row->invite_channel,
            'sent_at' => $row->sent_at,
            'completed_at' => $row->completed_at,
        ];
    }

    private function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function parseContactIds($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('intval', $value)));
        }
        if (is_numeric($value)) {
            return [(int) $value];
        }
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return array_values(array_filter(array_map('intval', $decoded)));
            }

            return array_values(array_filter(array_map('intval', preg_split('/[,\s]+/', $value))));
        }

        return [];
    }

    private function findOrCreateUserContact(User $user, ?string $email, ?string $phone, ?string $name): Contact
    {
        $email = $email ? trim($email) : null;
        $phone = $phone ? trim($phone) : null;
        if (!$email && !$phone) {
            throw new Exception('Either email or phone must be provided');
        }

        $contact = null;
        if ($email) {
            $contact = Contact::where('email', $email)->first();
        }
        if (!$contact && $phone) {
            $contact = Contact::where('phone', $phone)->first();
        }
        if (!$contact) {
            $contact = Contact::create([
                'user_id' => $user->id,
                'email' => $email,
                'phone' => $phone,
                'opt_in_at' => now(),
            ]);
        }

        ContactGroup::firstOrCreate(
            [
                'contact_id' => $contact->id,
                'groupable_type' => User::class,
                'groupable_id' => $user->id,
            ],
            [
                'name' => $name ?: ($contact->email ?: $contact->phone),
                'type' => 'contact',
                'allowed_to_contact' => true,
            ]
        );

        return $contact;
    }

    private function addContactToCampaign(SurveyCampaign $campaign, Contact $contact, User $user, ?string $name = null): SurveyContact
    {
        $userContactGroup = ContactGroup::firstOrCreate(
            [
                'contact_id' => $contact->id,
                'groupable_type' => User::class,
                'groupable_id' => $user->id,
            ],
            [
                'name' => $name ?: ($contact->email ?: $contact->phone),
                'type' => 'contact',
                'allowed_to_contact' => true,
            ]
        );

        $campaignContactGroup = ContactGroup::firstOrCreate(
            [
                'contact_id' => $contact->id,
                'groupable_type' => SurveyCampaign::class,
                'groupable_id' => $campaign->id,
            ],
            [
                'name' => $name ?: $userContactGroup->name,
                'type' => 'survey_contact',
                'allowed_to_contact' => true,
            ]
        );

        return SurveyContact::firstOrCreate(
            [
                'survey_campaign_id' => $campaign->id,
                'contact_group_id' => $campaignContactGroup->id,
            ],
            ['status' => 'pending']
        );
    }

    private function startCampaignCall(SurveyCampaign $campaign, SurveyContact $surveyContact, string $style): array
    {
        $user = $this->actorUser();
        Auth::setUser($user);
        $request = Request::create(
            '/api/survey-campaigns/'.$campaign->id.'/contacts/'.$surveyContact->id.'/start-survey',
            'POST',
            ['style' => $style]
        );
        $request->setUserResolver(fn () => $user);
        $response = app(SurveyCampaignController::class)->startSurvey($request, $campaign, $surveyContact);
        $body = json_decode($response->getContent(), true) ?: [];
        if ($response->getStatusCode() >= 400) {
            return [
                'called' => false,
                'error' => $body['message'] ?? $body['error'] ?? 'Failed to start survey call',
            ];
        }
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        return [
            'called' => true,
            'call_sid' => $data['call_sid'] ?? null,
            'conversation_id' => $data['conversation_id'] ?? null,
            'error' => null,
        ];
    }

    private function sendTakeInvite(SurveyCampaign $campaign, SurveyContact $surveyContact, bool $sendEmail): array
    {
        $surveyContact->loadMissing(['contactGroup.contact', 'campaign.survey']);
        $survey = $campaign->survey ?: $surveyContact->campaign?->survey;
        $contact = $surveyContact->contactGroup?->contact ?? $surveyContact->contact;
        $url = $this->issueTakeUrl($surveyContact);
        $emailed = false;
        $error = null;

        if ($sendEmail) {
            $email = $contact?->email;
            $label = $surveyContact->contactGroup?->name
                ?: $contact?->email
                ?: $contact?->phone
                ?: ('Contact #'.($contact?->id ?: $surveyContact->id));
            if (! $email) {
                $error = 'This contact has no email address.';
            } else {
                try {
                    Mail::send('emails.survey-invite', [
                        'surveyTitle' => $survey?->title ?: 'Survey',
                        'surveyDescription' => $survey?->description,
                        'contactName' => $label,
                        'url' => $url,
                    ], function ($message) use ($email, $survey) {
                        $message->to($email)->subject(($survey?->title ?: 'Survey').' — please respond');
                    });
                    $emailed = true;
                    $this->rememberInvite($surveyContact, 'email');
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }

        return [
            'url' => $url,
            'emailed' => $emailed,
            'error' => $error,
        ];
    }

    private function sendTakeSms(SurveyCampaign $campaign, SurveyContact $surveyContact, ?string $url = null): array
    {
        $surveyContact->loadMissing(['contactGroup.contact', 'campaign.survey']);
        $survey = $campaign->survey ?: $surveyContact->campaign?->survey;
        $contact = $surveyContact->contactGroup?->contact ?? $surveyContact->contact;
        $url = $url ?: $this->issueTakeUrl($surveyContact);
        $phone = $contact?->phone;
        if (! $phone) {
            return ['url' => $url, 'smsed' => false, 'error' => 'This contact has no phone number.'];
        }
        $title = $survey?->title ?: 'Survey';
        $sent = Twilio::sendSms($phone, $title.' — please respond: '.$url);
        if (empty($sent['success'])) {
            return ['url' => $url, 'smsed' => false, 'error' => $sent['error'] ?? 'SMS failed'];
        }
        $this->rememberInvite($surveyContact, 'sms');

        return ['url' => $url, 'smsed' => true, 'error' => null];
    }

    private function rememberInvite(SurveyContact $surveyContact, string $channel): void
    {
        $payload = [];
        if (! $surveyContact->invite_channel) {
            $payload['invite_channel'] = $channel;
        }
        if ($surveyContact->status === 'pending') {
            $payload['status'] = 'sent';
            $payload['sent_at'] = now();
        } elseif (! $surveyContact->sent_at) {
            $payload['sent_at'] = now();
        }
        if ($payload) {
            $surveyContact->update($payload);
        }
    }

    private function issueTakeUrl(SurveyContact $surveyContact): string
    {
        $token = Str::random(48);
        Cache::put('survey_take:'.$token, $surveyContact->id, now()->addDays(45));

        return rtrim((string) config('app.url'), '/').'/app/s/'.$token;
    }

    private function denyForeignSurvey(?Survey $survey): ?array
    {
        if (! $survey) {
            return ['success' => false, 'error' => 'Survey not found'];
        }
        $user = $this->user;
        if ($user && ($user->isAdmin() || (int) $user->id === 1 || (int) $survey->created_by === (int) $user->id)) {
            return null;
        }

        return ['success' => false, 'error' => 'You cannot open this survey.'];
    }
} 