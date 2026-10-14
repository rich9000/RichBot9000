<?php

namespace App\Services\Executors;

use App\Http\Controllers\BareCallController;
use App\Http\Controllers\SurveyCampaignController;
use App\Models\Assistant;
use App\Models\Contact;
use App\Models\ConversationPath;
use App\Models\Survey;
use App\Models\User;
use App\Services\ConversationPathTextRunner;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CallExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function call_options($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }

        $contacts = $this->ownedContacts()
            ->filter(fn (Contact $row) => trim((string) $row->phone) !== '')
            ->take(40)
            ->map(fn (Contact $row) => [
                'id' => $row->id,
                'name' => $row->name,
                'phone' => $row->phone,
            ])
            ->values();

        $easyNames = collect(config('easy_mode.pages', []))
            ->pluck('assistant_name')
            ->filter()
            ->map(fn ($name) => strtolower((string) $name))
            ->unique();

        $assistants = CatalogAccess::usableAssistantsQuery($this->user)->get()
            ->unique('id')
            ->values()
            ->reject(fn (Assistant $row) => $easyNames->contains(strtolower((string) $row->name)))
            ->map(fn (Assistant $row) => [
                'id' => $row->id,
                'name' => $row->name,
            ])
            ->values();

        $inbound = app(\App\Services\ConversationPathInboundService::class);
        $runner = app(ConversationPathTextRunner::class);
        $paths = $this->visiblePaths()->map(function (ConversationPath $row) use ($inbound, $runner) {
            return [
                'id' => $row->id,
                'name' => $row->name,
                'chat_capable' => $runner->isChatCapable($row),
                'inbound_numbers' => $inbound->numbersOnPath($row),
            ];
        })->values();

        $surveys = $this->visibleSurveys()->map(fn (Survey $row) => [
            'id' => $row->id,
            'title' => $row->title,
            'status' => $row->status,
        ])->values();

        return [
            'success' => true,
            'data' => [
                'contacts' => $contacts,
                'assistants' => $assistants,
                'paths' => $paths,
                'surveys' => $surveys,
            ],
        ];
    }

    public function call_start($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }

        Auth::setUser($this->user);

        try {
            $fromPage = $this->truthy($arguments['from_this_page'] ?? $arguments['from_web'] ?? false);
            $monitor = array_key_exists('add_monitor', $arguments)
                ? $this->truthy($arguments['add_monitor'])
                : true;
            $record = $this->truthy($arguments['record_call'] ?? false);
            $prompt = trim((string) ($arguments['prompt'] ?? ''));
            $room = trim((string) ($arguments['room'] ?? '')) ?: null;
            $extra = $this->parsePhones($arguments['additional_phones'] ?? null);

            $contact = $this->resolveContact($arguments);
            $phone = trim((string) ($arguments['phone_number'] ?? $arguments['phone'] ?? ''));
            if ($contact && $phone === '') {
                $phone = trim((string) $contact->phone);
            }

            $survey = $this->resolveSurvey($arguments);
            $path = $survey ? null : $this->resolvePath($arguments);
            $assistant = ($survey || $path) ? null : $this->resolveAssistant($arguments);

            if ($survey) {
                if ($fromPage && $phone === '') {
                    return ['success' => false, 'error' => 'A survey needs a contact or phone number to call.'];
                }
                if ($phone === '' && ! $contact) {
                    return ['success' => false, 'error' => 'Pick a contact or phone number for the survey call.'];
                }

                $completion = $this->resolveNamedAssistant($arguments, 'completion_assistant_id', 'completion_assistant_name');
                $completionPrompt = trim((string) ($arguments['completion_prompt'] ?? ''));
                if ($completion || $completionPrompt !== '') {
                    $survey->fill(array_filter([
                        'completion_assistant_id' => $completion?->id,
                        'completion_prompt' => $completionPrompt !== '' ? $completionPrompt : null,
                    ], fn ($value) => $value !== null));
                    $survey->save();
                }

                return $this->startSurveyCall($survey, $contact, $phone, $prompt, $room, $record, $monitor, $fromPage, [
                    'kind' => 'oneshot',
                    'completion_assistant_id' => $completion?->id ?: $survey->completion_assistant_id,
                    'completion_prompt' => $completionPrompt !== '' ? $completionPrompt : $survey->completion_prompt,
                ]);
            }

            if ($assistant && $prompt === '') {
                return ['success' => false, 'error' => 'Assistants need a prompt for this call.'];
            }
            if (! $assistant && ! $path && $phone === '' && ! $fromPage) {
                return ['success' => false, 'error' => 'Need a phone, a contact, an assistant, a path, or a survey.'];
            }
            if ($fromPage && ! $assistant && ! $path && $phone === '') {
                return ['success' => false, 'error' => 'This page can talk to an assistant. Pick an assistant, or a phone or contact.'];
            }
            if ($path && $fromPage && $phone === '') {
                return ['success' => false, 'error' => 'This page can talk to an assistant. Pick a phone or contact for a path.'];
            }

            $payload = [
                'phone_number' => $phone !== '' ? $phone : null,
                'additional_phones' => $extra ?: null,
                'room' => $room,
                'assistant_id' => $assistant?->id,
                'conversation_path_id' => $path?->id,
                'contact_id' => $contact?->id,
                'prompt' => $assistant ? $prompt : null,
                'add_monitor' => $monitor,
                'record_call' => $record,
            ];

            $request = Request::create('/api/assistant/call', 'POST', array_filter($payload, fn ($value) => $value !== null && $value !== []));
            $request->setUserResolver(fn () => $this->user);

            $response = app(BareCallController::class)->startCall($request);
            $body = json_decode($response->getContent(), true) ?: [];
            if (empty($body['success'])) {
                return ['success' => false, 'error' => $body['message'] ?? 'Failed to start call'];
            }

            $info = is_array($body['data'] ?? null) ? $body['data'] : [];
            $summary = $this->summary($fromPage, $contact, $phone, $assistant, $path, null);
            $join = $fromPage || $monitor;
            $talk = $fromPage;

            return [
                'success' => true,
                'message' => $body['message'] ?? 'Call started',
                'join' => $join,
                'talk' => $talk,
                'summary' => $summary,
                'data' => array_merge($info, [
                    'join' => $join,
                    'talk' => $talk,
                    'summary' => $summary,
                ]),
            ];
        } catch (ValidationException $e) {
            return ['success' => false, 'error' => implode(' ', $e->validator->errors()->all())];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function call_survey_oneshot($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }

        Auth::setUser($this->user);

        try {
            $fromPage = $this->truthy($arguments['from_this_page'] ?? $arguments['from_web'] ?? false);
            $monitor = array_key_exists('add_monitor', $arguments)
                ? $this->truthy($arguments['add_monitor'])
                : true;
            $record = $this->truthy($arguments['record_call'] ?? false);
            $room = trim((string) ($arguments['room'] ?? '')) ?: null;
            $title = trim((string) ($arguments['title'] ?? $arguments['survey_title'] ?? ''));
            $callPrompt = trim((string) ($arguments['call_prompt'] ?? $arguments['prompt'] ?? ''));
            $completionPrompt = trim((string) ($arguments['completion_prompt'] ?? ''));
            $questions = $this->parseQuestions($arguments['questions'] ?? '');

            if ($title === '') {
                return ['success' => false, 'error' => 'A survey title is required.'];
            }
            if (! $questions) {
                return ['success' => false, 'error' => 'Add at least one question.'];
            }

            $contact = $this->resolveContact($arguments);
            $phone = trim((string) ($arguments['phone_number'] ?? $arguments['phone'] ?? ''));
            if ($contact && $phone === '') {
                $phone = trim((string) $contact->phone);
            }
            if ($fromPage && $phone === '') {
                return ['success' => false, 'error' => 'A survey needs a contact or phone number to call.'];
            }
            if ($phone === '' && ! $contact) {
                return ['success' => false, 'error' => 'Pick a contact or phone number for the survey call.'];
            }

            $completion = $this->resolveNamedAssistant($arguments, 'completion_assistant_id', 'completion_assistant_name');

            $survey = Survey::create([
                'title' => $title,
                'description' => trim((string) ($arguments['description'] ?? '')) ?: 'One-shot survey call',
                'status' => 'active',
                'created_by' => $this->user->id,
                'assistant_id' => Survey::defaultCallAssistant()?->id,
                'call_prompt' => $callPrompt !== '' ? $callPrompt : null,
                'completion_assistant_id' => $completion?->id,
                'completion_prompt' => $completionPrompt !== '' ? $completionPrompt : null,
            ]);

            $created = [];
            foreach ($questions as $index => $question) {
                $parentId = null;
                $ref = $question['show_if_question'] ?? null;
                if ($ref !== null && $ref !== '') {
                    if (is_numeric($ref) && isset($created[(int) $ref - 1])) {
                        $parentId = $created[(int) $ref - 1]->id;
                    } else {
                        foreach ($created as $prior) {
                            if (strcasecmp($prior->question_text, (string) $ref) === 0) {
                                $parentId = $prior->id;
                                break;
                            }
                        }
                    }
                }
                $answer = trim((string) ($question['show_if_answer'] ?? ''));
                $created[] = $survey->questions()->create([
                    'question_text' => $question['question_text'],
                    'question_type' => $question['question_type'],
                    'options' => $question['options'],
                    'required' => $question['required'],
                    'order' => $index + 1,
                    'show_if_question_id' => $parentId,
                    'show_if_answer' => $parentId && $answer !== '' ? $answer : null,
                ]);
            }

            $result = $this->startSurveyCall($survey, $contact, $phone, $callPrompt, $room, $record, $monitor, $fromPage, [
                'name' => 'One-shot: '.($contact?->name ?: $title),
                'kind' => 'oneshot',
                'completion_assistant_id' => $completion?->id,
                'completion_prompt' => $completionPrompt !== '' ? $completionPrompt : null,
            ]);
            if (! empty($result['success']) && is_array($result['data'] ?? null)) {
                $result['data']['survey_id'] = $survey->id;
                $result['data']['survey_title'] = $survey->title;
                $result['data']['question_count'] = count($questions);
                $result['data']['completion_assistant_id'] = $completion?->id;
                $result['data']['completion_assistant_name'] = $completion?->name;
            }

            return $result;
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'call_options',
                'description' => 'List contacts with phone numbers, assistants, conversation paths, and surveys this user can start a call with',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'call_start',
                'description' => 'Start a phone or in-browser call. Look up names with call_options or contact_search first. Only call this when they clearly ask to start a call. Assistants need a prompt.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'contact_id', 'type' => 'integer', 'required' => false, 'description' => 'Contact to call (or the caller when this page is not talking)'],
                    ['name' => 'contact_name', 'type' => 'string', 'required' => false, 'description' => 'Contact name to look up'],
                    ['name' => 'phone_number', 'type' => 'string', 'required' => false, 'description' => 'Phone number to call'],
                    ['name' => 'additional_phones', 'type' => 'string', 'required' => false, 'description' => 'Extra numbers, comma-separated'],
                    ['name' => 'from_this_page', 'type' => 'boolean', 'required' => false, 'description' => 'True if this browser should talk on the call'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Voice assistant id'],
                    ['name' => 'assistant_name', 'type' => 'string', 'required' => false, 'description' => 'Voice assistant name'],
                    ['name' => 'conversation_path_id', 'type' => 'integer', 'required' => false, 'description' => 'Conversation path id'],
                    ['name' => 'path_name', 'type' => 'string', 'required' => false, 'description' => 'Conversation path name'],
                    ['name' => 'survey_id', 'type' => 'integer', 'required' => false, 'description' => 'Existing survey id to run by phone'],
                    ['name' => 'survey_name', 'type' => 'string', 'required' => false, 'description' => 'Existing survey title'],
                    ['name' => 'prompt', 'type' => 'string', 'required' => false, 'description' => 'What the assistant should do on this call'],
                    ['name' => 'completion_assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant that runs after this survey campaign'],
                    ['name' => 'completion_assistant_name', 'type' => 'string', 'required' => false, 'description' => 'Name of the after-campaign assistant'],
                    ['name' => 'completion_prompt', 'type' => 'string', 'required' => false, 'description' => 'Prompt for the after-campaign assistant'],
                    ['name' => 'add_monitor', 'type' => 'boolean', 'required' => false, 'description' => 'Listen in this browser. Default true.'],
                    ['name' => 'record_call', 'type' => 'boolean', 'required' => false, 'description' => 'Save audio on the server. Default false. The text transcript and the dialed number are still stored on the conversation when this is false.'],
                    ['name' => 'room', 'type' => 'string', 'required' => false, 'description' => 'Optional room name'],
                ],
            ],
            [
                'name' => 'call_survey_oneshot',
                'description' => 'Create a one-time survey, add the questions, set the after-campaign assistant and prompt, then call one person. Use this instead of call_start when they want a new survey. Only call when they clearly ask to start the call.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true, 'description' => 'Survey title'],
                    ['name' => 'questions', 'type' => 'string', 'required' => true, 'description' => 'Questions, one per line. Or JSON array of {question_text, question_type, options, show_if_question, show_if_answer}. question_type may be text, paragraph, single_choice, multiple_choice, boolean, rating, date, discussion, or repeatable. show_if_question is the 1-based index or text of an earlier question; show_if_answer is Yes, No, or a choice option.'],
                    ['name' => 'contact_id', 'type' => 'integer', 'required' => false, 'description' => 'Contact to call'],
                    ['name' => 'contact_name', 'type' => 'string', 'required' => false, 'description' => 'Contact name to look up'],
                    ['name' => 'phone_number', 'type' => 'string', 'required' => false, 'description' => 'Phone number to call'],
                    ['name' => 'call_prompt', 'type' => 'string', 'required' => false, 'description' => 'How the outbound survey voice should run this call'],
                    ['name' => 'completion_assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant that runs after the survey'],
                    ['name' => 'completion_assistant_name', 'type' => 'string', 'required' => false, 'description' => 'Name of the after-campaign assistant'],
                    ['name' => 'completion_prompt', 'type' => 'string', 'required' => false, 'description' => 'What the after-campaign assistant should do with the answers'],
                    ['name' => 'from_this_page', 'type' => 'boolean', 'required' => false, 'description' => 'True if this browser should talk'],
                    ['name' => 'add_monitor', 'type' => 'boolean', 'required' => false, 'description' => 'Listen in this browser. Default true.'],
                    ['name' => 'record_call', 'type' => 'boolean', 'required' => false, 'description' => 'Save audio on the server. Default false. The text transcript and the dialed number are still stored on the conversation when this is false.'],
                    ['name' => 'room', 'type' => 'string', 'required' => false, 'description' => 'Optional room name'],
                ],
            ],
        ];
    }

    private function startSurveyCall(
        Survey $survey,
        ?Contact $contact,
        string $phone,
        string $prompt,
        ?string $room,
        bool $record,
        bool $monitor,
        bool $fromPage,
        array $campaignAttrs = []
    ): array {
        if (! $contact && $phone !== '') {
            $added = (new ContactExecutor($this->user))->contact_add([
                'name' => $survey->title ?: $phone,
                'phone' => $phone,
            ]);
            $contactId = $added['data']['id'] ?? $added['data']->id ?? null;
            $contact = $contactId ? Contact::find($contactId) : null;
            if (! $contact) {
                return ['success' => false, 'error' => $added['error'] ?? 'Could not add this number as a contact.'];
            }
        }
        if (! $contact) {
            return ['success' => false, 'error' => 'A survey needs a contact or phone number to call.'];
        }

        $campaignRequest = Request::create('/api/surveys/'.$survey->id.'/campaigns', 'POST', array_filter([
            'name' => $campaignAttrs['name'] ?? ('One-shot: '.($contact?->name ?: ($survey->title ?: 'Survey call'))),
            'description' => $prompt !== '' ? $prompt : ($campaignAttrs['description'] ?? 'Single-recipient survey call'),
            'status' => 'active',
            'kind' => $campaignAttrs['kind'] ?? 'oneshot',
            'completion_assistant_id' => $campaignAttrs['completion_assistant_id'] ?? $survey->completion_assistant_id,
            'completion_prompt' => $campaignAttrs['completion_prompt'] ?? $survey->completion_prompt,
        ], fn ($value) => $value !== null && $value !== ''));
        $campaignRequest->setUserResolver(fn () => $this->user);
        $campaignResponse = app(SurveyCampaignController::class)->store($campaignRequest, $survey);
        $campaignBody = json_decode($campaignResponse->getContent(), true) ?: [];
        if ($campaignResponse->getStatusCode() >= 400) {
            return ['success' => false, 'error' => $this->errorFrom($campaignBody, 'Could not start a survey campaign.')];
        }
        $campaignId = $campaignBody['id'] ?? $campaignBody['data']['id'] ?? null;
        $campaign = $campaignId ? \App\Models\SurveyCampaign::find($campaignId) : null;
        if (! $campaign) {
            return ['success' => false, 'error' => 'Could not start a survey campaign.'];
        }

        $addRequest = Request::create('/api/survey-campaigns/'.$campaign->id.'/contacts', 'POST', [
            'contact_ids' => [$contact->id],
        ]);
        $addRequest->setUserResolver(fn () => $this->user);
        $addResponse = app(SurveyCampaignController::class)->addContacts($addRequest, $campaign);
        $addBody = json_decode($addResponse->getContent(), true) ?: [];
        if ($addResponse->getStatusCode() >= 400) {
            return ['success' => false, 'error' => $this->errorFrom($addBody, 'Could not add this number to the survey.')];
        }
        $added = $addBody['added_contacts'] ?? [];
        $surveyContact = is_array($added) ? ($added[0] ?? null) : null;
        $surveyContactId = is_array($surveyContact) ? ($surveyContact['id'] ?? null) : ($surveyContact->id ?? null);
        $surveyContact = $surveyContactId
            ? \App\Models\SurveyContact::find($surveyContactId)
            : \App\Models\SurveyContact::query()
                ->where('survey_campaign_id', $campaign->id)
                ->whereHas('contactGroup', fn ($q) => $q->where('contact_id', $contact->id))
                ->first();
        if (! $surveyContact) {
            return ['success' => false, 'error' => 'Could not add this number to the survey.'];
        }

        $startRequest = Request::create(
            '/api/survey-campaigns/'.$campaign->id.'/contacts/'.$surveyContact->id.'/start-survey',
            'POST',
            array_filter([
                'style' => 'casual',
                'room' => $room,
                'record_call' => $record,
            ], fn ($value) => $value !== null && $value !== '')
        );
        $startRequest->setUserResolver(fn () => $this->user);
        $started = app(SurveyCampaignController::class)->startSurvey($startRequest, $campaign, $surveyContact);
        $startedBody = json_decode($started->getContent(), true) ?: [];
        if ($started->getStatusCode() >= 400) {
            return ['success' => false, 'error' => $this->errorFrom($startedBody, 'Failed to start survey call')];
        }
        $info = is_array($startedBody['data'] ?? null) ? $startedBody['data'] : $startedBody;
        $summary = $this->summary($fromPage, $contact, (string) $contact->phone, null, null, $survey);
        $campaignId = $campaign->id;

        return [
            'success' => true,
            'message' => $startedBody['message'] ?? 'Survey call started',
            'join' => $fromPage || $monitor,
            'talk' => $fromPage,
            'summary' => $summary,
            'data' => array_merge($info, [
                'join' => $fromPage || $monitor,
                'talk' => $fromPage,
                'summary' => $summary,
                'survey_id' => $survey->id,
                'campaign_id' => $campaignId,
                'kind' => $campaign->kind,
                'completion_assistant_id' => $campaign->completion_assistant_id,
            ]),
        ];
    }

    private function ownedContacts()
    {
        return Contact::whereHas('contactGroups', function ($query) {
            $query->where('groupable_type', User::class)
                ->where('groupable_id', $this->user->id)
                ->where('type', '!=', 'deleted');
        })->with(['contactGroups' => function ($query) {
            $query->where('groupable_type', User::class)
                ->where('groupable_id', $this->user->id);
        }])->get();
    }

    private function visiblePaths()
    {
        $query = ConversationPath::query()->orderBy('name');
        if (! $this->user->isAdmin()) {
            $query->where(function ($q) {
                $q->where('user_id', $this->user->id)->orWhereNull('user_id');
            });
        }

        return $query->get();
    }

    private function visibleSurveys()
    {
        $query = Survey::query()->orderBy('title');
        if (! $this->user->isAdmin()) {
            $query->where('created_by', $this->user->id);
        }

        return $query->get();
    }

    private function resolveContact(array $arguments): ?Contact
    {
        $id = $arguments['contact_id'] ?? null;
        if ($id) {
            $row = $this->ownedContacts()->first(fn (Contact $row) => (int) $row->id === (int) $id);
            if (! $row) {
                throw new Exception('Contact not found');
            }

            return $row;
        }
        $name = trim((string) ($arguments['contact_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $row = $this->matchByName($this->ownedContacts(), $name, fn (Contact $row) => $row->name);
        if (! $row) {
            throw new Exception('No contact named '.$name);
        }

        return $row;
    }

    private function resolveAssistant(array $arguments): ?Assistant
    {
        $rows = CatalogAccess::usableAssistantsQuery($this->user)->get()->unique('id')->values();
        $easyNames = collect(config('easy_mode.pages', []))
            ->pluck('assistant_name')
            ->filter()
            ->map(fn ($name) => strtolower((string) $name))
            ->unique();
        $rows = $rows->reject(fn (Assistant $row) => $easyNames->contains(strtolower((string) $row->name)))->values();
        $id = $arguments['assistant_id'] ?? null;
        if ($id) {
            $row = $rows->first(fn (Assistant $row) => (int) $row->id === (int) $id);
            if (! $row) {
                throw new Exception('Assistant not found');
            }

            return $row;
        }
        $name = trim((string) ($arguments['assistant_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $row = $this->matchByName($rows, $name, fn (Assistant $row) => $row->name);
        if (! $row) {
            throw new Exception('No assistant named '.$name);
        }

        return $row;
    }

    private function resolveNamedAssistant(array $arguments, string $idKey, string $nameKey): ?Assistant
    {
        return $this->resolveAssistant([
            'assistant_id' => $arguments[$idKey] ?? null,
            'assistant_name' => $arguments[$nameKey] ?? null,
        ]);
    }

    private function parseQuestions($raw): array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $text = trim($raw);
            if (str_starts_with($text, '[')) {
                $decoded = json_decode($text, true);
                $items = is_array($decoded) ? $decoded : [];
            } else {
                $items = preg_split('/\r?\n+/', $text) ?: [];
            }
        }

        $allowed = \App\Support\SurveyQuestionTypes::allowed();
        $out = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $line = trim($item);
                $line = preg_replace('/^\s*\d+[\.\)]\s*/', '', $line);
                if ($line === '') {
                    continue;
                }
                $out[] = [
                    'question_text' => $line,
                    'question_type' => 'text',
                    'options' => null,
                    'required' => true,
                    'show_if_question' => null,
                    'show_if_answer' => null,
                ];
                continue;
            }
            if (! is_array($item)) {
                continue;
            }
            $text = trim((string) ($item['question_text'] ?? $item['text'] ?? $item['question'] ?? ''));
            if ($text === '') {
                continue;
            }
            $type = \App\Support\SurveyQuestionTypes::normalize((string) ($item['question_type'] ?? $item['type'] ?? 'text'));
            if (! in_array($type, $allowed, true)) {
                $type = 'text';
            }
            $options = \App\Support\SurveyQuestionTypes::parseOptions($item['options'] ?? null);
            $out[] = [
                'question_text' => $text,
                'question_type' => $type,
                'options' => $options ?: null,
                'required' => array_key_exists('required', $item) ? (bool) $item['required'] : true,
                'show_if_question' => $item['show_if_question'] ?? $item['show_if_question_index'] ?? $item['show_if_question_id'] ?? null,
                'show_if_answer' => isset($item['show_if_answer'])
                    ? trim((string) $item['show_if_answer'])
                    : (isset($item['show_if_equals']) ? trim((string) $item['show_if_equals']) : null),
            ];
        }

        return $out;
    }

    private function resolvePath(array $arguments): ?ConversationPath
    {
        $rows = $this->visiblePaths();
        $id = $arguments['conversation_path_id'] ?? $arguments['path_id'] ?? null;
        if ($id) {
            $row = $rows->first(fn (ConversationPath $row) => (int) $row->id === (int) $id);
            if (! $row) {
                throw new Exception('Conversation path not found');
            }

            return $row;
        }
        $name = trim((string) ($arguments['path_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $row = $this->matchByName($rows, $name, fn (ConversationPath $row) => $row->name);
        if (! $row) {
            throw new Exception('No conversation path named '.$name);
        }

        return $row;
    }

    private function resolveSurvey(array $arguments): ?Survey
    {
        $rows = $this->visibleSurveys();
        $id = $arguments['survey_id'] ?? null;
        if ($id) {
            $row = $rows->first(fn (Survey $row) => (int) $row->id === (int) $id);
            if (! $row) {
                throw new Exception('Survey not found');
            }

            return $row;
        }
        $name = trim((string) ($arguments['survey_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $row = $this->matchByName($rows, $name, fn (Survey $row) => $row->title);
        if (! $row) {
            throw new Exception('No survey named '.$name);
        }

        return $row;
    }

    private function matchByName($rows, string $name, callable $label)
    {
        $needle = strtolower(trim($name));
        $exact = $rows->first(fn ($row) => strtolower((string) $label($row)) === $needle);
        if ($exact) {
            return $exact;
        }

        return $rows->first(fn ($row) => str_contains(strtolower((string) $label($row)), $needle));
    }

    private function parsePhones($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(fn ($item) => trim((string) $item), $value)));
        }
        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/[,;]+/', $value) ?: [])));
    }

    private function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    private function summary(bool $fromPage, ?Contact $contact, string $phone, ?Assistant $assistant, ?ConversationPath $path, ?Survey $survey): string
    {
        $caller = $fromPage ? 'This page' : ($contact?->name ?: ($phone ?: 'Phone'));
        $target = $survey?->title ?: ($path?->name ?: ($assistant?->name ?: ($contact?->name ?: ($phone ?: 'Call'))));
        if ($fromPage && ($contact || $phone !== '') && ! $assistant && ! $path && ! $survey) {
            $target = $contact?->name ?: $phone;
        }

        return $caller.' → '.$target;
    }

    private function errorFrom(array $body, string $fallback): string
    {
        $error = $body['message'] ?? $body['error'] ?? $body['errors'] ?? $fallback;
        if (is_array($error)) {
            return implode(' ', \Illuminate\Support\Arr::flatten($error));
        }

        return (string) $error;
    }
}
