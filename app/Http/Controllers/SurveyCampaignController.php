<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Survey;
use App\Models\SurveyCampaign;
use App\Models\SurveyContact;
use App\Models\SurveyResponse;
use App\Models\Conversation;
use App\Models\ConversationPath;
use App\Models\User;
use App\Models\Assistant;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Events\StartPhoneCall;
use App\Services\Executors\SurveyExecutor;
use App\Services\SurveyCampaignCompletionService;
use App\Services\Twilio;
use App\Support\SurveyProgress;
use Illuminate\Support\Facades\Log;
use Twilio\Rest\Client as TwilioClient;


class SurveyCampaignController extends Controller
{


    

    /**
     * Display a listing of campaigns for a survey.
     */
    public function index(Survey $survey)
    {
        $this->authorize('view', $survey);
        
        $campaigns = $survey->campaigns()
            ->with('creator:id,name')
            ->withCount(['surveyContacts', 'responses'])
            ->orderBy('created_at', 'desc')
            ->get();
            
        return response()->json($campaigns);
    }

    /**
     * Store a newly created campaign in storage.
     */
    public function store(Request $request, Survey $survey)
    {
        $this->authorize('update', $survey);

        if ($request->input('completion_assistant_id') === '') {
            $request->merge(['completion_assistant_id' => null]);
        }
        if ($request->input('take_assistant_id') === '') {
            $request->merge(['take_assistant_id' => null]);
        }
        if ($request->input('take_playbook_id') === '') {
            $request->merge(['take_playbook_id' => null]);
        }
        if ($request->input('completion_playbook_id') === '') {
            $request->merge(['completion_playbook_id' => null]);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'nullable|in:pending,active,completed',
            'kind' => 'nullable|in:campaign,oneshot',
            'take_assistant_id' => 'nullable|integer|exists:assistants,id',
            'take_prompt' => 'nullable|string',
            'take_playbook_id' => 'nullable|integer|exists:ai_playbooks,id',
            'completion_playbook_id' => 'nullable|integer|exists:ai_playbooks,id',
            'completion_assistant_id' => 'nullable|integer|exists:assistants,id',
            'completion_prompt' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $status = $request->status ?? 'pending';

        $defaults = $survey->campaignDefaults();
        $campaign = $survey->campaigns()->create([
            'name' => $request->name,
            'description' => $request->description,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'status' => $status,
            'kind' => $request->kind ?? 'campaign',
            'invite_channel' => $request->input('invite_channel'),
            'created_by' => Auth::id(),
            'take_assistant_id' => $request->exists('take_assistant_id')
                ? $this->requestAssistantId($request, $request->user(), 'take_assistant_id')
                : $defaults['take_assistant_id'],
            'take_prompt' => $request->exists('take_prompt')
                ? $request->input('take_prompt')
                : $defaults['take_prompt'],
            'completion_assistant_id' => $request->exists('completion_assistant_id')
                ? $this->requestAssistantId($request, $request->user(), 'completion_assistant_id')
                : $defaults['completion_assistant_id'],
            'completion_prompt' => $request->exists('completion_prompt')
                ? $request->input('completion_prompt')
                : $defaults['completion_prompt'],
            'take_playbook_id' => $request->exists('take_playbook_id')
                ? $request->input('take_playbook_id')
                : ($defaults['take_playbook_id'] ?? null),
            'completion_playbook_id' => $request->exists('completion_playbook_id')
                ? $request->input('completion_playbook_id')
                : ($defaults['completion_playbook_id'] ?? null),
        ]);

        if ($survey->status === 'draft') {
            $survey->update(['status' => 'active']);
        }

        return response()->json($campaign->fresh(), 201);
    }

    /**
     * Send this survey to one contact as a one-shot campaign.
     */
    public function oneshot(Request $request, Survey $survey)
    {
        $validator = Validator::make($request->all(), [
            'contact_id' => 'nullable|integer|exists:contacts,id',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'name' => 'nullable|string|max:255',
            'send_email' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if ($survey->questions()->count() < 1) {
            return response()->json(['message' => 'Add at least one question before sending.'], 422);
        }

        $executor = new SurveyExecutor($request->user());
        $result = $executor->survey_oneshot_send([
            'survey_id' => $survey->id,
            'contact_id' => $request->input('contact_id'),
            'email' => $request->input('email'),
            'phone' => $request->input('phone'),
            'name' => $request->input('name'),
            'send_email' => $request->boolean('send_email'),
        ]);

        if (empty($result['success'])) {
            return response()->json(['message' => $result['error'] ?? 'Could not send this one-shot.'], 422);
        }

        return response()->json($result['data'], 201);
    }

    /**
     * Display the specified campaign.
     */
    public function show(SurveyCampaign $campaign)
    {
        $this->authorize('view', $campaign->survey);
        

        $campaign->load(['creator:id,name', 'survey.assistant:id,name', 'survey.takeAssistant:id,name', 'survey.completionAssistant:id,name', 'survey.takePlaybook:id,name,slug', 'survey.completionPlaybook:id,name,slug', 'takeAssistant:id,name', 'completionAssistant:id,name', 'takePlaybook:id,name,slug', 'completionPlaybook:id,name,slug']);
        $campaign->loadCount(['surveyContacts', 'responses']);
        $statusCounts = $campaign->surveyContacts()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $campaign->setAttribute('status_counts', [
            'pending' => (int) ($statusCounts['pending'] ?? 0),
            'sent' => (int) ($statusCounts['sent'] ?? 0),
            'in_progress' => (int) ($statusCounts['in_progress'] ?? 0),
            'completed' => (int) ($statusCounts['completed'] ?? 0),
        ]);

        if ($campaign->survey) {
            $call = $campaign->survey->resolveCallAssistant();
            $campaign->survey->setAttribute('call_assistant', $call ? [
                'id' => $call->id,
                'name' => $call->name,
            ] : null);
            $surveyCompletion = $campaign->survey->completionAssistant;
            $campaign->survey->setAttribute('completion_assistant', $surveyCompletion ? [
                'id' => $surveyCompletion->id,
                'name' => $surveyCompletion->name,
            ] : null);
            $surveyTake = $campaign->survey->takeAssistant;
            $campaign->survey->setAttribute('take_assistant', $surveyTake ? [
                'id' => $surveyTake->id,
                'name' => $surveyTake->name,
            ] : null);
        }

        $this->presentCompletion($campaign);

        return response()->json($campaign);
    }

    /**
     * Update the specified campaign in storage.
     */
    public function update(Request $request, SurveyCampaign $campaign)
    {
        $this->authorize('update', $campaign->survey);

        if ($request->input('completion_assistant_id') === '') {
            $request->merge(['completion_assistant_id' => null]);
        }
        if ($request->input('take_assistant_id') === '') {
            $request->merge(['take_assistant_id' => null]);
        }
        if ($request->input('take_playbook_id') === '') {
            $request->merge(['take_playbook_id' => null]);
        }
        if ($request->input('completion_playbook_id') === '') {
            $request->merge(['completion_playbook_id' => null]);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'nullable|in:pending,active,completed',
            'kind' => 'nullable|in:campaign,oneshot',
            'invite_channel' => 'nullable|in:email,sms,phone',
            'take_assistant_id' => 'nullable|integer|exists:assistants,id',
            'take_prompt' => 'nullable|string',
            'take_playbook_id' => 'nullable|integer|exists:ai_playbooks,id',
            'completion_playbook_id' => 'nullable|integer|exists:ai_playbooks,id',
            'completion_assistant_id' => 'nullable|integer|exists:assistants,id',
            'completion_prompt' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $status = $request->status ?? $campaign->status;
        $campaign->loadMissing('survey:id,status');
        if ($status === 'active' && $campaign->survey?->status === 'draft') {
            return response()->json(['message' => 'Publish the survey before starting an active campaign.'], 422);
        }

        $wasComplete = $campaign->status === 'completed';
        $payload = [
            'name' => $request->name,
            'description' => $request->description,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'status' => $status,
            'kind' => $request->kind ?? $campaign->kind,
        ];
        if ($request->exists('invite_channel')) {
            $payload['invite_channel'] = $request->input('invite_channel') ?: null;
        }
        if ($request->exists('completion_assistant_id')) {
            $payload['completion_assistant_id'] = $this->requestAssistantId($request, $request->user(), 'completion_assistant_id');
        }
        if ($request->exists('completion_prompt')) {
            $payload['completion_prompt'] = $request->input('completion_prompt');
        }
        if ($request->exists('take_assistant_id')) {
            $payload['take_assistant_id'] = $this->requestAssistantId($request, $request->user(), 'take_assistant_id');
        }
        if ($request->exists('take_prompt')) {
            $payload['take_prompt'] = $request->input('take_prompt');
        }
        if ($request->exists('take_playbook_id')) {
            $payload['take_playbook_id'] = $request->input('take_playbook_id') ?: null;
        }
        if ($request->exists('completion_playbook_id')) {
            $payload['completion_playbook_id'] = $request->input('completion_playbook_id') ?: null;
        }

        $campaign->update($payload);

        if (! $wasComplete && $campaign->fresh()->status === 'completed') {
            app(SurveyCampaignCompletionService::class)->queue($campaign);
        }

        return $this->show($campaign->fresh());
    }

    public function runCompletion(Request $request, SurveyCampaign $campaign)
    {
        $assistant = $campaign->resolvedCompletionAssistant();
        if (! $assistant) {
            return response()->json(['message' => 'Pick a completion assistant first.'], 422);
        }
        if ($assistant && $request->user() && ! CatalogAccess::mayUseAssistant($request->user(), $assistant)) {
            return response()->json(['message' => 'You cannot use that assistant.'], 403);
        }

        $conversation = app(SurveyCampaignCompletionService::class)->runIfReady($campaign, true);
        $campaign->refresh();
        $this->presentCompletion($campaign);

        if (! $conversation && $campaign->completion_error) {
            return response()->json([
                'message' => $campaign->completion_error,
                'campaign' => $campaign,
            ], 422);
        }

        return response()->json([
            'message' => $conversation ? 'Completion assistant ran.' : 'Nothing to run.',
            'conversation_id' => $conversation?->id,
            'campaign' => $campaign,
        ]);
    }

    /**
     * Remove the specified campaign from storage.
     */
    public function destroy(SurveyCampaign $campaign)
    {
        $this->authorize('update', $campaign->survey);
        
        $campaign->delete();

        return response()->json(null, 204);
    }

    /**
     * Get all contacts for a campaign.
     */
    public function getContacts(SurveyCampaign $campaign)
    {
        $contacts = $campaign->surveyContacts()
            ->with(['contactGroup.contact:id,email,phone,opt_in_at', 'response:id,survey_contact_id,completed_at'])
            ->get()
            ->map(function (SurveyContact $row) {
                $contact = $row->contactGroup?->contact;
                return [
                    'id' => $row->id,
                    'status' => $row->status,
                    'invite_channel' => $row->invite_channel,
                    'sent_at' => $row->sent_at,
                    'completed_at' => $row->completed_at,
                    'name' => $row->contactGroup?->name ?: ($contact?->email ?: $contact?->phone),
                    'email' => $contact?->email,
                    'phone' => $contact?->phone,
                    'response_id' => $row->response?->id,
                ];
            });

        return response()->json($contacts);
    }

    /**
     * Add contacts to a campaign.
     */
    public function addContacts(Request $request, SurveyCampaign $campaign)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'contact_ids' => 'nullable|array',
            'contact_ids.*' => 'integer|exists:contacts,id',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:20',
            'name' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $executor = new SurveyExecutor($user);
        $result = $executor->survey_campaign_contacts_add([
            'campaign_id' => $campaign->id,
            'contact_ids' => $request->input('contact_ids', []),
            'email' => $request->input('email'),
            'phone' => $request->input('phone'),
            'name' => $request->input('name'),
        ]);

        if (empty($result['success'])) {
            return response()->json([
                'message' => $result['error'] ?? 'Could not add contacts.',
                'errors' => [$result['error'] ?? 'Could not add contacts.'],
            ], 422);
        }

        $added = $result['data'] ?? [];

        return response()->json([
            'message' => count($added).' contacts added to campaign',
            'added_contacts' => $added,
            'errors' => $result['errors'] ?? [],
        ]);
    }

    /**
     * Remove a contact from a campaign.
     */
    public function removeContact(SurveyCampaign $campaign, SurveyContact $surveyContact)
    {
        // Ensure the contact belongs to this campaign
        if ($surveyContact->survey_campaign_id !== $campaign->id) {
            return response()->json(['message' => 'Contact not found in this campaign'], 404);
        }
        
        $surveyContact->delete();

        return response()->json(null, 204);
    }

    /**
     * Start a survey call for a contact.
     */
    public function startSurvey(Request $request, SurveyCampaign $campaign, SurveyContact $surveyContact)
    {
        $this->authorize('update', $campaign->survey);
        
        // Ensure the contact belongs to this campaign
        if ($surveyContact->survey_campaign_id !== $campaign->id) {
            return response()->json(['message' => 'Contact not found in this campaign'], 404);
        }

        $surveyContact->loadMissing(['contactGroup.contact', 'campaign']);
        $contact = $surveyContact->contact ?? $surveyContact->contactGroup?->contact;
        $contactId = $contact?->id;
        $targetNumber = $this->formatPhoneNumber($contact?->phone);
        if (!$targetNumber || $targetNumber === '+') {
            return response()->json(['message' => 'This contact has no phone number.'], 422);
        }





        Log::info("[SurveyCampaignController][startSurvey] **********************", 
        ['surveyContact' => $surveyContact,
        'campaign' => $campaign,
        'request' => $request->all()   ]);




        $validator = Validator::make($request->all(), [
            'style' => 'required|in:casual,formal',
            'room' => 'nullable|string',
            'record_call' => 'nullable|boolean',
            'assistant_id' => 'nullable|integer|exists:assistants,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $campaign->loadMissing('survey');
        $overrideId = $request->filled('assistant_id') ? (int) $request->input('assistant_id') : null;
        if ($overrideId) {
            $override = Assistant::find($overrideId);
            if (! $override || ! CatalogAccess::mayUseAssistant($request->user(), $override)) {
                return response()->json(['message' => 'You cannot use that assistant.'], 403);
            }
        }
        $callAssistant = $campaign->survey?->resolveCallAssistant($overrideId);
        if (! $callAssistant) {
            return response()->json(['message' => 'Pick a survey call assistant on the survey page first.'], 422);
        }

        try {
            $response = SurveyProgress::responseFor($surveyContact, true);
            if ($response->completed_at) {
                return response()->json(['message' => 'This contact already completed the survey.'], 409);
            }
            if (! $response->started_at) {
                $response->started_at = now();
                $response->save();
            }

            $answerCount = $response->answers()->count();
            $surveyContact->update([
                'status' => 'in_progress',
                'sent_at' => $surveyContact->sent_at ?: now(),
                'invite_channel' => $surveyContact->invite_channel ?: 'phone',
            ]);

        $contactName = $contact?->name ?: 'this person';
        $callPrompt = trim((string) $campaign->survey?->call_prompt);

        $pathState = [
            'survey_id' => $campaign->survey_id,
            'campaign_id' => $campaign->id,
            'response_id' => $response->id,
            'contact' => $contact,
            'style' => $request->style,
            'contact_id' => $contactId,
            'campaign_contact_id' => $surveyContact->id,
            'outbound' => true,
            'call_assistant_id' => $callAssistant?->id,
            'survey_title' => $campaign->survey?->title,
            'call_prompt' => $callPrompt !== '' ? $callPrompt : null,
        ];

            $conversationPrompt = "Outbound survey call. You already called {$contactName}. Lightly confirm you have the right person, then run the survey. Do not interrogate or stall on identity.";
            if ($answerCount > 0) {
                $conversationPrompt .= ' They already answered some questions on another channel. Continue from the next unanswered question. Do not re-ask questions they already answered.';
            }
            if ($callPrompt !== '') {
                $conversationPrompt .= "\n\n".$callPrompt;
            }

            // Create a conversation with the survey path
            $conversation = Conversation::create([
                'type' => 'survey_call',
                'status' => 'active',
                'user_id' => $request->user()?->id ?: $campaign->created_by,
                'assistant_id' => $callAssistant?->id,
                'prompt' => $conversationPrompt,
                'path_state' => $pathState
            ]);            
            
            $conversation->room = $request->input('room') ?: $conversation->id;
            $conversation->save();

            if ($request->boolean('record_call')) {
                $conversation->addToPathState('monitor_call', [
                    'recordAudio' => true,
                    'startInteractive' => false,
                    'assistantId' => null,
                ]);
            }
                
                $conversationPath = ConversationPath::where('name','RichBot 9000 Survey')->first();
                $conversation->conversationPath()->associate($conversationPath);
                $conversation->save();



                $sid = env('TWILIO_SID');
                $token = env('TWILIO_TOKEN');
                $twilioNumber = \App\Models\PhoneNumber::twilioCallerId();
           

          
            $call = $client = new TwilioClient($sid, $token);

            Log::info("Starting call to $targetNumber from $twilioNumber in room $conversation->room");

            Log::info(config('app.url')."/api/conversation-path-call/continue/{$conversation->id}");
            Log::info("conversationId: {$conversation->id}",['conversation'=>$conversation]);

            $call = $client->calls->create(
                $targetNumber,
                $twilioNumber,
                ["url" => config('app.url')."/api/conversation-path-call/continue/{$conversation->id}"]
            );


            $path_state = $conversation->path_state;
            $path_state['twilio_call'] = [
                'CallSid' => $call->sid,
                'CallStatus' => $call->status,
                'CallDuration' => $call->duration,
                'CallDirection' => $call->direction,
                'CallFrom' => $call->from,
                'CallTo' => $call->to,
                'twilio_number' => $twilioNumber,
            ];
            $conversation->path_state = $path_state;
            $conversation->save();


            
            Log::info('[SurveyCampaignController][startSurvey]', [
                'phone_number' => $targetNumber,
                'room' => $conversation->room,
                'call_sid' => $call->sid,
                'conversation_id' => $conversation->id,
                'conversation_path' => $conversation->conversationPath->name,
                'path_state' => $pathState
            ]);

            $ticket = Str::random(48);
            Cache::put('voice_ticket:'.$ticket, [
                'user_id' => $request->user()?->id,
                'conversation_id' => $conversation->id,
                'room' => $conversation->room,
            ], now()->addMinutes(30));

            return response()->json([
                'message' => 'Survey call started successfully',
                'data' => [
                    'response_id' => $response->id,
                    'conversation_id' => $conversation->id,
                    'call_sid' => $call->sid,
                    'call_id' => $call->sid,
                    'room' => $conversation->room,
                    'ticket' => $ticket,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to start survey call', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Start a campaign for multiple contacts.
     */
    public function bulkStartCampaign(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'campaign_id' => 'required|exists:survey_campaigns,id',
            'contact_ids' => 'required|array',
            'contact_ids.*' => 'exists:survey_contacts,id',
            'style' => 'required|in:casual,formal'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $campaign = SurveyCampaign::findOrFail($request->campaign_id);
            $results = [];
            $errors = [];

            foreach ($request->contact_ids as $contactId) {
                try {
                    $surveyContact = SurveyContact::findOrFail($contactId);
                    
                    // Ensure the contact belongs to this campaign
                    if ($surveyContact->survey_campaign_id !== $campaign->id) {
                        $errors[] = "Contact ID {$contactId} not found in this campaign";
                        continue;
                    }

                    // Create a new survey response
                    $response = SurveyResponse::create([
                        'survey_id' => $campaign->survey_id,
                        'survey_campaign_id' => $campaign->id,
                        'survey_contact_id' => $surveyContact->id,
                        'contact_id' => $surveyContact->contact_id,
                        'started_at' => now()
                    ]);

                    // Update contact status
                    $surveyContact->update([
                        'status' => 'in_progress',
                        'sent_at' => now()
                    ]);

                    // Create a conversation with the survey path
                    $conversation = Conversation::create([
                        'contact_id' => $surveyContact->contact_id,
                        'type' => 'survey',
                        'status' => 'active',
                        'metadata' => [
                            'survey_id' => $campaign->survey_id,
                            'campaign_id' => $campaign->id,
                            'response_id' => $response->id,
                            'style' => $request->style
                        ]
                    ]);

                    // Trigger the phone call
                    event(new StartPhoneCall($conversation));

                    $results[] = [
                        'contact_id' => $contactId,
                        'response_id' => $response->id,
                        'conversation_id' => $conversation->id
                    ];
                } catch (\Exception $e) {
                    $errors[] = "Error processing contact ID {$contactId}: " . $e->getMessage();
                }
            }

            return response()->json([
                'message' => count($results) . ' survey calls started successfully',
                'results' => $results,
                'errors' => $errors
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to start survey calls', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Start a new campaign for a survey with multiple contacts.
     */
    public function startSurveyCampaign(Request $request, Survey $survey)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'contact_ids' => 'required|array',
            'contact_ids.*' => 'exists:contacts,id',
            'style' => 'required|in:casual,formal'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if ($survey->status === 'draft') {
            return response()->json(['message' => 'Publish the survey before starting an active campaign.'], 422);
        }

        try {
            // Create the campaign
            $campaign = $survey->campaigns()->create([
                'name' => $request->name,
                'description' => $request->description,
                'status' => 'active',
                'created_by' => Auth::id()
            ]);

            $results = [];
            $errors = [];

            // Add contacts to the campaign and start surveys
            foreach ($request->contact_ids as $contactId) {
                try {
                    // Create survey contact
                    $surveyContact = SurveyContact::create([
                        'survey_campaign_id' => $campaign->id,
                        'contact_id' => $contactId,
                        'status' => 'pending'
                    ]);

                    // Create survey response
                    $response = SurveyResponse::create([
                        'survey_id' => $survey->id,
                        'survey_campaign_id' => $campaign->id,
                        'survey_contact_id' => $surveyContact->id,
                        'contact_id' => $contactId,
                        'started_at' => now()
                    ]);

                    // Update contact status
                    $surveyContact->update([
                        'status' => 'in_progress',
                        'sent_at' => now()
                    ]);

                    // Create conversation
                    $conversation = Conversation::create([
                        'contact_id' => $contactId,
                        'type' => 'survey',
                        'status' => 'active',
                        'metadata' => [
                            'survey_id' => $survey->id,
                            'campaign_id' => $campaign->id,
                            'response_id' => $response->id,
                            'style' => $request->style
                        ]
                    ]);

                    // Trigger the phone call
                    event(new StartPhoneCall($conversation));

                    $results[] = [
                        'contact_id' => $contactId,
                        'survey_contact_id' => $surveyContact->id,
                        'response_id' => $response->id,
                        'conversation_id' => $conversation->id
                    ];
                } catch (\Exception $e) {
                    $errors[] = "Error processing contact ID {$contactId}: " . $e->getMessage();
                }
            }

            return response()->json([
                'message' => 'Campaign created and ' . count($results) . ' survey calls started successfully',
                'campaign_id' => $campaign->id,
                'results' => $results,
                'errors' => $errors
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to create campaign and start survey calls', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Issue (and optionally email) a unique web take link for one contact.
     */
    public function issueTakeLink(Request $request, SurveyCampaign $campaign, SurveyContact $surveyContact)
    {
        if ($surveyContact->survey_campaign_id !== $campaign->id) {
            return response()->json(['message' => 'Contact not found in this campaign'], 404);
        }

        $campaign->loadMissing('survey:id,title,description');
        $surveyContact->loadMissing('contactGroup.contact');
        $contact = $surveyContact->contactGroup?->contact ?? $surveyContact->contact;
        $token = Str::random(48);
        Cache::put('survey_take:'.$token, $surveyContact->id, now()->addDays(45));
        $url = rtrim((string) config('app.url'), '/').'/app/s/'.$token;

        $emailed = false;
        $smsed = false;
        if ($request->boolean('email')) {
            $email = $contact?->email;
            if (!$email) {
                return response()->json(['message' => 'This contact has no email address.'], 422);
            }
            try {
                Mail::send('emails.survey-invite', [
                    'surveyTitle' => $campaign->survey?->title ?: 'Survey',
                    'surveyDescription' => $campaign->survey?->description,
                    'contactName' => $surveyContact->contactGroup?->name,
                    'url' => $url,
                ], function ($message) use ($email, $campaign) {
                    $message->to($email)->subject(($campaign->survey?->title ?: 'Survey').' — please respond');
                });
                $emailed = true;
            } catch (\Throwable $e) {
                return response()->json([
                    'url' => $url,
                    'emailed' => false,
                    'smsed' => false,
                    'message' => 'Link created but email failed: '.$e->getMessage(),
                ], 502);
            }
            $this->markInvited($surveyContact, 'email');
        }

        if ($request->boolean('sms')) {
            $phone = $contact?->phone;
            if (!$phone) {
                return response()->json(['message' => 'This contact has no phone number.'], 422);
            }
            $title = $campaign->survey?->title ?: 'Survey';
            $sent = Twilio::sendSms($phone, $title.' — please respond: '.$url);
            if (empty($sent['success'])) {
                return response()->json([
                    'url' => $url,
                    'emailed' => $emailed,
                    'smsed' => false,
                    'message' => 'Link created but SMS failed: '.($sent['error'] ?? 'unknown error'),
                ], 502);
            }
            $smsed = true;
            $this->markInvited($surveyContact, 'sms');
        }

        return response()->json([
            'url' => $url,
            'emailed' => $emailed,
            'smsed' => $smsed,
        ]);
    }

    private function markInvited(SurveyContact $surveyContact, string $channel): void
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

    /**
     * Format phone number to standard format
     */
    private function formatPhoneNumber($number)
    {
        // Remove any non-digit characters
        $number = preg_replace('/[^0-9]/', '', $number);
        
        // Add country code if not present
        if (strlen($number) === 10) {
            $number = '1' . $number;
        }
        
        return '+' . $number;
    }

    private function requestAssistantId(Request $request, $user, string $field): ?int
    {
        $id = $request->input($field);
        if ($id === '' || $id === null) {
            return null;
        }
        $assistant = Assistant::find((int) $id);
        if (! $assistant) {
            return null;
        }
        if ($user && ! CatalogAccess::mayUseAssistant($user, $assistant)) {
            abort(response()->json(['message' => 'You cannot use that assistant.'], 403));
        }

        return (int) $assistant->id;
    }

    private function completionAssistantId(Request $request, $user): ?int
    {
        return $this->requestAssistantId($request, $user, 'completion_assistant_id');
    }

    private function presentCompletion(SurveyCampaign $campaign): void
    {
        $own = $campaign->relationLoaded('completionAssistant')
            ? $campaign->completionAssistant
            : $campaign->completionAssistant()->first();
        $surveyDefault = $campaign->survey?->completionAssistant;
        $assistant = $own ?: $surveyDefault;
        $campaign->setAttribute('completion_assistant', $assistant ? [
            'id' => $assistant->id,
            'name' => $assistant->name,
        ] : null);
        $campaign->setAttribute('completion_inherited', ! $own && (bool) $surveyDefault);
        $campaign->setAttribute('completion_prompt_resolved', $campaign->completion_prompt ?: $campaign->survey?->completion_prompt);
        $campaign->setAttribute('completion_ready', (bool) $assistant);
        $campaign->setAttribute('completion_finished', app(SurveyCampaignCompletionService::class)->isFinished($campaign));

        $ownTake = $campaign->relationLoaded('takeAssistant')
            ? $campaign->takeAssistant
            : $campaign->takeAssistant()->first();
        $surveyTake = $campaign->survey?->takeAssistant;
        $take = $ownTake ?: $surveyTake;
        $campaign->setAttribute('take_assistant', $take ? [
            'id' => $take->id,
            'name' => $take->name,
        ] : null);
        $campaign->setAttribute('take_inherited', ! $ownTake && (bool) $surveyTake);
        $campaign->setAttribute('take_prompt_resolved', $campaign->take_prompt ?: $campaign->survey?->take_prompt);
        $ownTakePlaybook = $campaign->relationLoaded('takePlaybook')
            ? $campaign->takePlaybook
            : $campaign->takePlaybook()->first();
        $surveyTakePlaybook = $campaign->survey?->takePlaybook;
        $takePlaybook = $ownTakePlaybook ?: $surveyTakePlaybook;
        $campaign->setAttribute('take_playbook', $takePlaybook ? [
            'id' => $takePlaybook->id,
            'name' => $takePlaybook->name,
            'slug' => $takePlaybook->slug,
        ] : null);
        $ownCompletionPlaybook = $campaign->relationLoaded('completionPlaybook')
            ? $campaign->completionPlaybook
            : $campaign->completionPlaybook()->first();
        $surveyCompletionPlaybook = $campaign->survey?->completionPlaybook;
        $completionPlaybook = $ownCompletionPlaybook ?: $surveyCompletionPlaybook;
        $campaign->setAttribute('completion_playbook', $completionPlaybook ? [
            'id' => $completionPlaybook->id,
            'name' => $completionPlaybook->name,
            'slug' => $completionPlaybook->slug,
        ] : null);
    }
} 