<?php

namespace App\Services;

use App\Models\AiModel;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Parameter;
use App\Models\Survey;
use App\Models\Tool;
use App\Models\ToolGroup;
use App\Models\User;
use App\Support\SurveyQuestionTypes;
use App\Support\SurveySkipLogic;
use App\Services\Executors\MailPortalExecutor;
use App\Services\Executors\MeetingBuilderExecutor;
use App\Services\Executors\MeetingTakeawayExecutor;
use App\Services\Executors\AssistantBuilderExecutor;
use App\Services\Executors\AudioBuilderExecutor;
use App\Services\Executors\DocumentBuilderExecutor;
use App\Services\Executors\DisplayExecutor;
use App\Services\Executors\BareServerExecutor;
use App\Services\Executors\CallExecutor;
use App\Services\Executors\ContactExecutor;
use App\Services\Executors\ConversationListExecutor;
use App\Services\Executors\CronbotBuilderExecutor;
use App\Services\Executors\QueueBuilderExecutor;
use App\Services\Executors\IntegrationBuilderExecutor;
use App\Services\Executors\OpenAiStatusExecutor;
use App\Services\Executors\OpenAIImageExecutor;
use App\Services\Executors\PageNoteBuilderExecutor;
use App\Services\Executors\PathBuilderExecutor;
use App\Services\Executors\PhoneTreeBuilderExecutor;
use App\Services\Executors\ProjectBuilderExecutor;
use App\Services\Executors\RemoteRichbotBuilderExecutor;
use App\Services\Executors\ScriptBuilderExecutor;
use App\Services\Executors\SkillBuilderExecutor;
use App\Services\Executors\SmsBuilderExecutor;
use App\Services\Executors\ToolGroupBuilderExecutor;
use App\Services\Executors\ToolsBuilderExecutor;
use App\Services\Executors\TwilioStatusExecutor;
use App\Services\Executors\UserBuilderExecutor;
use App\Services\Executors\AppointmentBuilderExecutor;
use App\Services\Executors\ApprovalExecutor;
use App\Services\Executors\PlaybookBuilderExecutor;
use App\Services\Tools\CatalogAccess;
use GuzzleHttp\Client;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class EasyModeService
{
    public function page(string $key): array
    {
        $page = config('easy_mode.pages.'.$key);
        if (! is_array($page)) {
            throw new RuntimeException('Unknown easy-mode page.');
        }
        $page['key'] = $key;

        return $page;
    }

    public function payload(User $user, string $key): array
    {
        $page = $this->page($key);
        $assistant = $this->resolveAssistant($user, $page);

        $tools = [];
        if ($assistant) {
            $assistant->loadMissing('tools');
            $approvals = app(\App\Services\Tools\ToolApprovalService::class);
            $tools = $assistant->tools
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->map(fn (Tool $tool) => [
                    'id' => $tool->id,
                    'name' => $tool->name,
                    'description' => $tool->description ?: $tool->summary,
                    'requires_approval' => $approvals->needsApproval($tool, $assistant),
                ])
                ->values()
                ->all();
        }

        return [
            'page' => $key,
            'title' => $page['title'],
            'hint' => $page['hint'],
            'placeholder' => $page['placeholder'],
            'examples' => array_values(array_filter($page['examples'] ?? [])),
            'lock_id' => $page['lock_id'] ?? null,
            'lock_title' => $page['lock_title'] ?? null,
            'ready' => (bool) $assistant,
            'assistant' => $assistant ? [
                'id' => $assistant->id,
                'name' => $assistant->name,
            ] : null,
            'tools' => $tools,
            'setup' => $assistant
                ? null
                : 'No assistant on this page yet. An admin needs a public assistant named '.$page['assistant_name'].' with the page tools attached.',
        ];
    }

    public function startConversation(User $user, string $key, array $context = [], ?string $conversationId = null): Conversation
    {
        $page = $this->page($key);
        $assistant = $this->resolveAssistant($user, $page);
        if (! $assistant) {
            throw new RuntimeException($this->payload($user, $key)['setup']);
        }
        if (! CatalogAccess::mayUseAssistant($user, $assistant)) {
            throw new RuntimeException('You cannot use the assistant for this page.');
        }

        $lockId = $this->lockIdFromContext($page, $context);
        $lockTitle = $this->lockTitleFromContext($page, $context);
        if (($page['lock_id'] ?? null) && str_ends_with($key, '-show') && ! $lockId) {
            throw new RuntimeException('Easy mode on this page needs a '.$page['lock_id'].'.');
        }

        if ($conversationId) {
            $existing = Conversation::query()->find($conversationId);
            if ($existing
                && (int) $existing->user_id === (int) $user->id
                && (int) $existing->assistant_id === (int) $assistant->id) {
                if ($this->adoptConversation($existing, $key, $lockId, $context)) {
                    return $existing;
                }
            }
        }

        $easy = [
            'page' => $key,
        ];
        if (! empty($context['page_path'])) {
            $easy['page_path'] = (string) $context['page_path'];
        }
        if ($page['lock_id'] ?? null) {
            $easy[$page['lock_id']] = $lockId;
        }
        if (($page['lock_title'] ?? null) && $lockTitle) {
            $easy[$page['lock_title']] = $lockTitle;
        }

        $conversation = Conversation::create([
            'title' => $lockId
                ? 'Easy mode · '.($lockTitle ?: $page['title']).' #'.$lockId
                : 'Easy mode · '.$page['title'],
            'assistant_id' => $assistant->id,
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'model_id' => $assistant->model_id,
            'system_message' => $assistant->system_message,
            'path_state' => [
                'easy_mode' => $easy,
            ],
        ]);

        if ($assistant->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }
        $contextMessage = $this->contextMessage($key, $context);
        if ($contextMessage !== '') {
            $conversation->addMessage('system', $contextMessage);
        }

        return $conversation;
    }

    public function transcribe(UploadedFile $file): string
    {
        TokenBudget::assertCanSpend();
        $apiKey = config('services.openai.api_key') ?: env('OPENAI_API_KEY');
        $office = config('services.whisper');
        $cortana = config('services.cortana');
        $officeReady = rtrim((string) ($office['base_url'] ?? ''), '/') !== '' && (string) ($office['api_key'] ?? '') !== '';
        $cortanaReady = rtrim((string) ($cortana['base_url'] ?? ''), '/') !== '' && (string) ($cortana['api_key'] ?? '') !== '';
        if (! $apiKey && ! $officeReady && ! $cortanaReady) {
            throw new RuntimeException('Speech-to-text is not configured.');
        }

        $client = new Client(['timeout' => 60]);
        $filename = $file->getClientOriginalName() ?: 'audio.webm';
        $preferred = (string) ($office['provider'] ?? 'rich_office');
        $order = array_values(array_unique([$preferred, 'openai']));
        $heardModel = 'whisper-1';
        $response = null;
        foreach ($order as $provider) {
            $target = $this->transcriptionTarget($provider, $apiKey);
            if ($target === null) {
                continue;
            }
            $handle = fopen($file->getRealPath(), 'r');
            try {
                $heardModel = $target['model'];
                $response = $client->post($target['url'], [
                    'headers' => array_merge([
                        'Authorization' => 'Bearer '.$target['key'],
                    ], $target['headers']),
                    'multipart' => [
                        [
                            'name' => 'file',
                            'contents' => $handle,
                            'filename' => $filename,
                        ],
                        [
                            'name' => 'model',
                            'contents' => $target['model'],
                        ],
                    ],
                ]);
                break;
            } catch (\Throwable $e) {
                Log::warning('Speech-to-text failed', ['provider' => $provider, 'error' => $e->getMessage()]);
                $response = null;
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }

        if ($response === null) {
            throw new RuntimeException('Speech-to-text is not available.');
        }

        $body = json_decode((string) $response->getBody(), true);
        $text = trim((string) ($body['text'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('Could not hear anything. Try again.');
        }

        UsageRecorder::recordTranscription(
            $heardModel,
            UsageRecorder::audioMsFromFile($file->getRealPath()),
            'EasyModeService::transcribe'
        );

        return $text;
    }

    private function transcriptionTarget(string $provider, ?string $openAiKey): ?array
    {
        if ($provider === 'rich_office') {
            $office = config('services.whisper');
            $base = rtrim((string) ($office['base_url'] ?? ''), '/');
            $key = (string) ($office['api_key'] ?? '');
            if ($base === '' || $key === '') {
                return null;
            }

            return [
                'url' => $base.'/v1/audio/transcriptions',
                'key' => $key,
                'model' => (string) ($office['model'] ?? 'whisper-1'),
                'headers' => [],
            ];
        }

        if ($provider === 'cortana') {
            $cortana = config('services.cortana');
            $base = rtrim((string) ($cortana['base_url'] ?? ''), '/');
            $key = (string) ($cortana['api_key'] ?? '');
            if ($base === '' || $key === '') {
                return null;
            }

            return [
                'url' => $base.'/audio/transcriptions',
                'key' => $key,
                'model' => 'whisper-1',
                'headers' => array_filter([
                    'CF-Access-Client-Id' => $cortana['cf_access_client_id'] ?? null,
                    'CF-Access-Client-Secret' => $cortana['cf_access_client_secret'] ?? null,
                ]),
            ];
        }

        if (! $openAiKey) {
            return null;
        }

        return [
            'url' => 'https://api.openai.com/v1/audio/transcriptions',
            'key' => $openAiKey,
            'model' => 'whisper-1',
            'headers' => [],
        ];
    }

    public function resolveAssistant(User $user, array $page): ?Assistant
    {
        if (($page['assistant_name'] ?? '') === 'Surveys') {
            $this->ensureContactAddFlag();
            $this->ensureSurveyUpdateSchema();
            $this->ensureCampaignStartTool();
        } else {
            $this->ensureExecutorTools($page);
        }
        if (CatalogAccess::isCatalogAdmin($user)) {
            $this->ensurePageAssistant($user, $page);
        }

        $name = $page['assistant_name'];
        $required = $page['required_tools'] ?? [];
        $candidates = CatalogAccess::usableAssistantsQuery($user)
            ->with('tools')
            ->get()
            ->unique('id')
            ->values();

        $named = $candidates->first(function (Assistant $assistant) use ($name) {
            return strcasecmp((string) $assistant->name, (string) $name) === 0;
        });
        if ($named && $this->hasRequiredTools($named, $required)) {
            return $named;
        }

        return $candidates->first(fn (Assistant $assistant) => $this->hasRequiredTools($assistant, $required));
    }

    private function hasRequiredTools(Assistant $assistant, array $required): bool
    {
        if (! $required) {
            return true;
        }
        $names = $assistant->tools->pluck('name')->map(fn ($name) => strtolower((string) $name));

        foreach ($required as $need) {
            if (! $names->contains(strtolower($need))) {
                return false;
            }
        }

        return true;
    }

    private function ensurePageAssistant(User $user, array $page): Assistant
    {
        if (($page['assistant_name'] ?? '') === 'Surveys') {
            $this->ensureContactAddFlag();
            $this->ensureSurveyUpdateSchema();
            $this->ensureSurveyQuestionSchema();
            $this->ensureCampaignStartTool();
        } else {
            $this->ensureExecutorTools($page);
        }

        $name = $page['assistant_name'];
        $system = $this->systemMessageFor($page);
        if ($name === 'Surveys') {
            Survey::ensureOutboundCallAssistant();
        }
        $assistant = Assistant::query()->where('name', $name)->first();
        if (! $assistant) {
            $modelId = AiModel::query()->where('name', 'like', 'gpt-%')->orderBy('id')->value('id')
                ?: Assistant::query()->whereNotNull('model_id')->value('model_id');
            $assistant = Assistant::create([
                'user_id' => $user->id,
                'name' => $name,
                'system_message' => $system,
                'model_id' => $modelId,
                'type' => 'assistant',
                'interactive' => true,
                'is_public' => true,
            ]);
        } else {
            $assistant->fill([
                'is_public' => true,
                'interactive' => true,
            ]);
            if (! $assistant->system_message || in_array($name, ['Surveys', 'CronBots', 'Assistants', 'Call', 'Displays', 'Playbooks'], true)) {
                $assistant->system_message = $system;
            }
            $assistant->save();
        }

        $toolIds = $this->pageToolIds($page);
        if ($toolIds) {
            $existing = $assistant->tools()->pluck('assistant_tool.requires_approval', 'tools.id');
            $payload = [];
            foreach ($toolIds as $id) {
                $payload[$id] = ['requires_approval' => $existing[$id] ?? null];
            }
            $assistant->tools()->sync($payload);
        }

        return $assistant->load('tools');
    }

    /**
     * @return array<int, int>
     */
    private function pageToolIds(array $page): array
    {
        if (($page['assistant_name'] ?? '') === 'Surveys') {
            $groupNames = ['Survey Management'];
            $fromGroups = ToolGroup::query()
                ->whereIn('name', $groupNames)
                ->with('tools')
                ->get()
                ->flatMap(fn (ToolGroup $group) => $group->tools->pluck('id'))
                ->all();

            $fromNames = Tool::query()
                ->where(function ($q) {
                    $q->where('name', 'like', 'survey_%')
                        ->orWhere('name', 'like', 'surveys_%');
                })
                ->pluck('id')
                ->all();

            return array_values(array_unique(array_map('intval', array_merge($fromGroups, $fromNames))));
        }

        $names = collect(config('easy_mode.pages', []))
            ->filter(fn ($row) => is_array($row) && strcasecmp((string) ($row['assistant_name'] ?? ''), (string) ($page['assistant_name'] ?? '')) === 0)
            ->flatMap(fn ($row) => $row['tool_names'] ?? $row['required_tools'] ?? [])
            ->filter()
            ->unique()
            ->values()
            ->all();
        if (! $names) {
            return [];
        }

        return Tool::query()->whereIn('name', $names)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function ensureExecutorTools(array $page): void
    {
        $classes = $page['executors'] ?? [];
        $one = $this->executorClassFor($page);
        if ($one) {
            $classes[] = $one;
        }
        foreach (array_unique($classes) as $class) {
            if (! is_string($class) || ! class_exists($class) || ! method_exists($class, 'getMethodSchema')) {
                continue;
            }
            try {
                $executor = new $class(null);
            } catch (\ArgumentCountError $e) {
                $executor = new $class();
            }
            $createdIds = [];
            foreach ($executor->getMethodSchema() as $toolData) {
                if (empty($toolData['name'])) {
                    continue;
                }
                $createdIds[] = $this->upsertTool($toolData, $class)->id;
            }
            $groupName = $page['tool_group'] ?? null;
            if ($groupName && $createdIds) {
                $this->ensureNamedToolGroup(
                    $groupName,
                    $page['tool_group_description'] ?? ('Tools from '.$groupName),
                    $createdIds
                );
            }
        }
    }

    /**
     * @param  array<int, int>  $toolIds
     */
    private function ensureNamedToolGroup(string $name, string $description, array $toolIds): void
    {
        $ownerId = User::query()->orderBy('id')->value('id');
        $group = ToolGroup::withTrashed()->firstOrNew(['name' => $name]);
        if ($group->exists && $group->trashed()) {
            $group->restore();
        }
        $group->fill([
            'description' => $description ?: $group->description,
            'type' => $group->type ?: ToolGroup::TYPE_GLOBAL,
            'user_id' => $group->user_id ?: $ownerId,
        ]);
        $group->save();
        $group->tools()->syncWithoutDetaching($toolIds);
    }

    private function executorClassFor(array $page): ?string
    {
        return match ($page['assistant_name'] ?? '') {
            'Assistants' => AssistantBuilderExecutor::class,
            'Tools', 'Catalog Tools' => ToolsBuilderExecutor::class,
            'CronBots' => CronbotBuilderExecutor::class,
            'My Queue' => QueueBuilderExecutor::class,
            'Projects' => ProjectBuilderExecutor::class,
            'Meetings' => MeetingBuilderExecutor::class,
            'Meeting Takeaway' => MeetingTakeawayExecutor::class,
            'Appointments' => AppointmentBuilderExecutor::class,
            'Contacts' => ContactExecutor::class,
            'Integrations' => IntegrationBuilderExecutor::class,
            'Page notes' => PageNoteBuilderExecutor::class,
            'Tool Groups' => ToolGroupBuilderExecutor::class,
            'Conversation Paths' => PathBuilderExecutor::class,
            'Phone Trees' => PhoneTreeBuilderExecutor::class,
            'SMS' => SmsBuilderExecutor::class,
            'Approvals' => ApprovalExecutor::class,
            'Images' => OpenAIImageExecutor::class,
            'Displays' => DisplayExecutor::class,
            'Remote Richbots' => RemoteRichbotBuilderExecutor::class,
            'Conversations' => ConversationListExecutor::class,
            'Users' => UserBuilderExecutor::class,
            'Audio' => AudioBuilderExecutor::class,
            'Documents' => DocumentBuilderExecutor::class,
            'Scripts' => ScriptBuilderExecutor::class,
            'Skills' => SkillBuilderExecutor::class,
            'Call' => CallExecutor::class,
            'Playbooks' => PlaybookBuilderExecutor::class,
            'Bare server' => BareServerExecutor::class,
            'Twilio Status' => TwilioStatusExecutor::class,
            'OpenAI Status' => OpenAiStatusExecutor::class,
            'Email' => MailPortalExecutor::class,
            default => null,
        };
    }

    private function upsertTool(array $toolData, string $executorClass): Tool
    {
        $tool = Tool::query()->firstOrNew(['name' => $toolData['name']]);
        $tool->fill([
            'description' => $toolData['description'] ?? $tool->description,
            'strict' => $toolData['strict'] ?? true,
            'source' => 'native',
            'executor_class' => $executorClass,
            'executor_method' => $toolData['name'],
        ]);
        $tool->save();
        foreach ($toolData['parameters'] ?? [] as $param) {
            Parameter::query()->updateOrCreate(
                ['tool_id' => $tool->id, 'name' => $param['name']],
                [
                    'type' => $param['type'] ?? 'string',
                    'description' => $param['description'] ?? '',
                    'required' => (bool) ($param['required'] ?? false),
                ]
            );
        }

        return $tool;
    }

    private function systemMessageFor(array $page): string
    {
        if (! empty($page['system_message'])) {
            return $page['system_message'];
        }
        if (($page['assistant_name'] ?? '') === 'Surveys') {
            return $this->surveySystemMessage();
        }

        return 'You help this user on this page. Use tools. Keep replies short.';
    }

    private function ensureSurveyUpdateSchema(): void
    {
        $tool = Tool::query()->where('name', 'survey_update')->first();
        if (! $tool) {
            return;
        }
        Parameter::query()->where('tool_id', $tool->id)->where('name', 'survey_data')->delete();
        $params = [
            'survey_id' => ['type' => 'integer', 'required' => true, 'description' => 'Survey id'],
            'title' => ['type' => 'string', 'required' => false, 'description' => 'New survey title'],
            'description' => ['type' => 'string', 'required' => false, 'description' => 'Survey description'],
            'status' => ['type' => 'string', 'required' => false, 'description' => 'draft, active, or archived'],
        ];
        foreach ($params as $name => $row) {
            Parameter::query()->updateOrCreate(
                ['tool_id' => $tool->id, 'name' => $name],
                $row
            );
        }
    }

    private function ensureSurveyQuestionSchema(): void
    {
        $description = SurveyQuestionTypes::toolTypeDescription();
        $optionsHelp = 'Choice options, or follow-up prompts for discussion/repeatable (JSON array or CSV / one per line)';
        foreach (['survey_question_create', 'survey_question_update'] as $name) {
            $tool = Tool::query()->where('name', $name)->first();
            if (! $tool) {
                continue;
            }
            if ($name === 'survey_question_create') {
                $tool->description = 'Add a question to a survey. '.SurveyQuestionTypes::authoringAdvice();
                $tool->save();
            }
            $fields = $name === 'survey_question_create'
                ? [
                    'survey_id' => ['type' => 'integer', 'required' => true, 'description' => 'Survey id'],
                    'question_text' => ['type' => 'string', 'required' => true, 'description' => 'The question to ask'],
                    'question_type' => ['type' => 'string', 'required' => true, 'description' => $description],
                    'options' => ['type' => 'string', 'required' => false, 'description' => $optionsHelp],
                    'required' => ['type' => 'boolean', 'required' => false, 'description' => 'Whether the question is required'],
                    'order' => ['type' => 'integer', 'required' => false, 'description' => 'Order in the survey'],
                    'show_if_question_id' => ['type' => 'integer', 'required' => false, 'description' => SurveySkipLogic::questionIdToolHelp()],
                    'show_if_answer' => ['type' => 'string', 'required' => false, 'description' => SurveySkipLogic::answerToolHelp()],
                ]
                : [
                    'question_id' => ['type' => 'integer', 'required' => true, 'description' => 'Question id'],
                    'question_text' => ['type' => 'string', 'required' => true, 'description' => 'The question to ask'],
                    'question_type' => ['type' => 'string', 'required' => true, 'description' => $description],
                    'options' => ['type' => 'string', 'required' => false, 'description' => $optionsHelp],
                    'required' => ['type' => 'boolean', 'required' => false, 'description' => 'Whether the question is required'],
                    'order' => ['type' => 'integer', 'required' => false, 'description' => 'Order in the survey'],
                    'show_if_question_id' => ['type' => 'integer', 'required' => false, 'description' => SurveySkipLogic::questionIdToolHelp()],
                    'show_if_answer' => ['type' => 'string', 'required' => false, 'description' => SurveySkipLogic::answerToolHelp()],
                ];
            foreach ($fields as $param => $row) {
                Parameter::query()->updateOrCreate(
                    ['tool_id' => $tool->id, 'name' => $param],
                    $row
                );
            }
        }
        $create = Tool::query()->where('name', 'survey_create')->first();
        if ($create) {
            Parameter::query()->updateOrCreate(
                ['tool_id' => $create->id, 'name' => 'title'],
                ['type' => 'string', 'required' => true, 'description' => 'Survey title']
            );
            Parameter::query()->updateOrCreate(
                ['tool_id' => $create->id, 'name' => 'description'],
                ['type' => 'string', 'required' => false, 'description' => 'Survey description']
            );
        }
    }

    private function ensureContactAddFlag(): void
    {
        $tool = Tool::query()->where('name', 'survey_campaign_contacts_add')->first();
        if (! $tool) {
            return;
        }
        if (! $tool->requires_approval) {
            $tool->requires_approval = true;
            $tool->save();
        }
        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'all_directory_contacts'],
            [
                'type' => 'boolean',
                'required' => false,
                'description' => 'If true, add every contact from the current user\'s directory to this campaign.',
            ]
        );
    }

    private function ensureCampaignStartTool(): void
    {
        $tool = $this->upsertTool([
            'name' => 'survey_campaign_start',
            'description' => 'Start a campaign. Pass channel=email, sms, or phone as the first outreach method. That queues for approval. Later takes on any channel share the same answers. Do not use survey_start for launching.',
            'strict' => true,
            'parameters' => [
                [
                    'name' => 'campaign_id',
                    'type' => 'integer',
                    'required' => true,
                    'description' => 'ID of the campaign to start',
                ],
                [
                    'name' => 'channel',
                    'type' => 'string',
                    'required' => false,
                    'description' => 'First outreach: email, sms, or phone. After that, web, SMS, and the call all continue the same take.',
                ],
                [
                    'name' => 'send_email',
                    'type' => 'boolean',
                    'required' => false,
                    'description' => 'Also email a take link. Default true unless channel is set.',
                ],
                [
                    'name' => 'send_sms',
                    'type' => 'boolean',
                    'required' => false,
                    'description' => 'Also text a take link',
                ],
                [
                    'name' => 'send_phone',
                    'type' => 'boolean',
                    'required' => false,
                    'description' => 'Also place an outbound survey call',
                ],
                [
                    'name' => 'style',
                    'type' => 'string',
                    'required' => false,
                    'description' => 'Call style: casual (default) or formal',
                ],
            ],
        ], \App\Services\Executors\SurveyExecutor::class);

        if (! $tool->requires_approval) {
            $tool->requires_approval = true;
            $tool->save();
        }

        $group = ToolGroup::query()->where('name', 'Survey Management')->first();
        if ($group && ! $group->tools()->where('tools.id', $tool->id)->exists()) {
            $group->tools()->attach($tool->id);
        }
    }

    private function contextMessage(string $key, array $context): string
    {
        $page = $this->page($key);
        $today = now('America/Chicago');
        $lines = [
            'The user is in the RichBot app easy-mode widget. Do the work with tools. Do not only describe the steps.',
            'If a write is queued for approval, tell them it is waiting in the app approval queue. Do not try to approve it yourself. Say that only after a tool result says pending_approval.',
            'Today is '.$today->format('l, F j, Y').' in America/Chicago. Tomorrow is '.$today->copy()->addDay()->format('l, F j, Y').'. For appointments and meetings, pass a naive local datetime with no offset, such as '.$today->format('Y-m-d').' 15:00:00, and set timezone to America/Chicago.',
            'A delete opens a confirmation on screen. Call the delete tool once and wait. Do not ask them to type yes.',
        ];
        $template = trim((string) ($page['instructions'] ?? ''));
        if ($template !== '') {
            $lockId = $this->lockIdFromContext($page, $context);
            $lockTitle = $this->lockTitleFromContext($page, $context);
            $replacements = [
                '{survey_id}' => (string) ($context['survey_id'] ?? ''),
                '{survey_title}' => (string) ($context['survey_title'] ?? $context['title'] ?? ''),
                '{assistant_id}' => (string) ($context['assistant_id'] ?? ''),
                '{assistant_name}' => (string) ($context['assistant_name'] ?? $context['name'] ?? ''),
                '{tool_id}' => (string) ($context['tool_id'] ?? ''),
                '{tool_name}' => (string) ($context['tool_name'] ?? $context['name'] ?? ''),
                '{cronbot_id}' => (string) ($context['cronbot_id'] ?? ''),
                '{cronbot_name}' => (string) ($context['cronbot_name'] ?? $context['name'] ?? ''),
                '{project_id}' => (string) ($context['project_id'] ?? ''),
                '{project_name}' => (string) ($context['project_name'] ?? $context['name'] ?? ''),
                '{appointment_id}' => (string) ($context['appointment_id'] ?? ''),
                '{appointment_title}' => (string) ($context['appointment_title'] ?? $context['title'] ?? ''),
                '{meeting_id}' => (string) ($context['meeting_id'] ?? ''),
                '{meeting_title}' => (string) ($context['meeting_title'] ?? $context['title'] ?? ''),
                '{contact_id}' => (string) ($context['contact_id'] ?? ''),
                '{contact_name}' => (string) ($context['contact_name'] ?? $context['name'] ?? ''),
                '{integration_id}' => (string) ($context['integration_id'] ?? ''),
                '{integration_name}' => (string) ($context['integration_name'] ?? $context['service'] ?? $context['name'] ?? ''),
                '{page_note_id}' => (string) ($context['page_note_id'] ?? ''),
                '{page_note_title}' => (string) ($context['page_note_title'] ?? $context['title'] ?? ''),
                '{path_id}' => (string) ($context['path_id'] ?? ''),
                '{path_name}' => (string) ($context['path_name'] ?? $context['name'] ?? ''),
                '{phone_tree_id}' => (string) ($context['phone_tree_id'] ?? ''),
                '{phone_tree_name}' => (string) ($context['phone_tree_name'] ?? $context['name'] ?? ''),
                '{tool_group_id}' => (string) ($context['tool_group_id'] ?? ''),
                '{tool_group_name}' => (string) ($context['tool_group_name'] ?? $context['name'] ?? ''),
                '{remote_richbot_id}' => (string) ($context['remote_richbot_id'] ?? ''),
                '{remote_richbot_name}' => (string) ($context['remote_richbot_name'] ?? $context['name'] ?? ''),
                '{page_path}' => (string) ($context['page_path'] ?? ''),
                '{queue_id}' => (string) ($context['queue_id'] ?? ''),
                '{queue_name}' => (string) ($context['queue_name'] ?? $context['name'] ?? ''),
                '{playbook_id}' => (string) ($context['playbook_id'] ?? ''),
                '{playbook_name}' => (string) ($context['playbook_name'] ?? $context['name'] ?? ''),
                '{user_id}' => (string) ($context['user_id'] ?? ''),
                '{user_name}' => (string) ($context['user_name'] ?? $context['name'] ?? ''),
                '{script_id}' => (string) ($context['script_id'] ?? ''),
                '{script_name}' => (string) ($context['script_name'] ?? $context['name'] ?? ''),
                '{audio_file_id}' => (string) ($context['audio_file_id'] ?? ''),
                '{audio_file_name}' => (string) ($context['audio_file_name'] ?? $context['name'] ?? ''),
                '{document_id}' => (string) ($context['document_id'] ?? ''),
                '{document_name}' => (string) ($context['document_name'] ?? $context['name'] ?? ''),
                '{skill_id}' => (string) ($context['skill_id'] ?? ''),
                '{skill_name}' => (string) ($context['skill_name'] ?? $context['name'] ?? ''),
                '{phone_number_id}' => (string) ($context['phone_number_id'] ?? ''),
                '{phone_number_name}' => (string) ($context['phone_number_name'] ?? $context['name'] ?? ''),
            ];
            if ($page['lock_id'] ?? null) {
                $replacements['{'.$page['lock_id'].'}'] = (string) ($lockId ?: '');
            }
            if ($page['lock_title'] ?? null) {
                $replacements['{'.$page['lock_title'].'}'] = (string) ($lockTitle ?: '');
            }
            $lines[] = strtr($template, $replacements);
        }

        return implode(' ', $lines);
    }

    public function lockToSurvey(Conversation $conversation, int $surveyId, ?string $title = null): void
    {
        $this->lockToPage($conversation, 'survey-show', 'survey_id', $surveyId, $title, 'survey_title');
    }

    public function lockToPage(
        Conversation $conversation,
        string $pageKey,
        string $lockKey,
        int $lockId,
        ?string $title = null,
        ?string $titleKey = null
    ): void {
        $page = $this->page($pageKey);
        $titleKey = $titleKey ?: ($page['lock_title'] ?? null);
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        $already = isset($easy[$lockKey]) ? (int) $easy[$lockKey] : 0;
        $easy['page'] = $pageKey;
        $easy[$lockKey] = $lockId;
        if ($title && $titleKey) {
            $easy[$titleKey] = $title;
        }
        $state['easy_mode'] = $easy;
        $conversation->path_state = $state;
        $conversation->title = 'Easy mode · '.($title ?: $page['title']).' #'.$lockId;
        $conversation->save();

        if ($already !== $lockId) {
            $label = $title ? ' named "'.$title.'"' : '';
            $conversation->addMessage(
                'system',
                'This session is now locked to '.$lockKey.' '.$lockId.$label.'. Every tool that takes '.$lockKey.' MUST use '.$lockId.'. Do not create a new one. Do not work on any other '.$page['title'].'.'
            );
        }
    }

    public function navigateFromTool(string $methodName, $data): ?string
    {
        if (! is_array($data) || empty($data['success'])) {
            return null;
        }
        $row = $data['data'] ?? null;
        if (is_object($row)) {
            $row = method_exists($row, 'toArray') ? $row->toArray() : (array) $row;
        }
        if (! is_array($row) || empty($row['id'])) {
            return null;
        }
        if (in_array($methodName, ['survey_create', 'surveys_create', 'survey_get'], true)) {
            return '/surveys/'.$row['id'];
        }
        if ($methodName === 'survey_campaign_create') {
            $surveyId = $row['survey_id'] ?? null;
            if ($surveyId) {
                return '/surveys/'.$surveyId.'/campaigns/'.$row['id'];
            }
        }
        if ($methodName === 'assistant_create') {
            return '/assistants/'.$row['id'];
        }
        if ($methodName === 'cronbot_create') {
            return '/cronbots/'.$row['id'];
        }
        if ($methodName === 'project_create') {
            return '/projects/'.$row['id'];
        }
        if ($methodName === 'queue_create') {
            return '/queues/'.$row['id'];
        }
        if ($methodName === 'playbook_create') {
            return '/admin/playbooks/'.$row['id'];
        }
        if ($methodName === 'playbook_get') {
            return '/admin/playbooks/'.$row['id'];
        }
        if ($methodName === 'appointment_create') {
            return '/appointments/'.$row['id'];
        }
        if ($methodName === 'meeting_create') {
            return '/meetings/'.$row['id'];
        }
        if ($methodName === 'contact_add') {
            return '/contacts/'.$row['id'];
        }
        if ($methodName === 'integration_create') {
            return '/integrations/'.$row['id'];
        }
        if ($methodName === 'page_note_create') {
            return '/page-notes/'.$row['id'];
        }
        if ($methodName === 'path_create') {
            return '/admin/paths/'.$row['id'];
        }
        if ($methodName === 'phone_tree_create') {
            return '/admin/paths/'.$row['id'];
        }
        if ($methodName === 'tool_create') {
            return '/tools/'.$row['id'];
        }
        if ($methodName === 'tool_group_create') {
            return '/admin/tool-groups/'.$row['id'];
        }
        if ($methodName === 'phone_tree_create') {
            return '/admin/phone-trees/'.$row['id'];
        }
        if ($methodName === 'user_create') {
            return '/admin/users/'.$row['id'];
        }
        if ($methodName === 'script_create') {
            return '/admin/scripts/'.$row['id'];
        }
        if ($methodName === 'skill_create') {
            return '/skills/'.$row['id'];
        }
        if ($methodName === 'document_create') {
            return '/documents/'.$row['id'];
        }
        if (in_array($methodName, ['update_display', 'get_display'], true)) {
            return '/displays/'.$row['id'];
        }

        return null;
    }

    public function followCreate(Conversation $conversation, string $methodName, $data): void
    {
        if (! is_array($data) || empty($data['success'])) {
            return;
        }
        $row = $data['data'] ?? null;
        if (is_object($row)) {
            $row = method_exists($row, 'toArray') ? $row->toArray() : (array) $row;
        }
        if (! is_array($row) || empty($row['id'])) {
            return;
        }
        $map = [
            'survey_create' => ['survey-show', 'survey_id', 'survey_title', 'title'],
            'surveys_create' => ['survey-show', 'survey_id', 'survey_title', 'title'],
            'survey_get' => ['survey-show', 'survey_id', 'survey_title', 'title'],
            'assistant_create' => ['assistant-show', 'assistant_id', 'assistant_name', 'name'],
            'cronbot_create' => ['cronbot-show', 'cronbot_id', 'cronbot_name', 'name'],
            'project_create' => ['project-show', 'project_id', 'project_name', 'name'],
            'queue_create' => ['queue-show', 'queue_id', 'queue_name', 'name'],
            'playbook_create' => ['admin-playbook-show', 'playbook_id', 'playbook_name', 'name'],
            'playbook_get' => ['admin-playbook-show', 'playbook_id', 'playbook_name', 'name'],
            'appointment_create' => ['appointment-show', 'appointment_id', 'appointment_title', 'title'],
            'meeting_create' => ['meeting-show', 'meeting_id', 'meeting_title', 'title'],
            'contact_add' => ['contact-show', 'contact_id', 'contact_name', 'name'],
            'integration_create' => ['integration-show', 'integration_id', 'integration_name', 'service'],
            'page_note_create' => ['page-note-show', 'page_note_id', 'page_note_title', 'title'],
            'path_create' => ['conversation-path-show', 'path_id', 'path_name', 'name'],
            'tool_create' => ['tool-show', 'tool_id', 'tool_name', 'name'],
            'tool_group_create' => ['admin-tool-group-show', 'tool_group_id', 'tool_group_name', 'name'],
            'phone_tree_create' => ['phone-tree-show', 'phone_tree_id', 'phone_tree_name', 'name'],
            'user_create' => ['admin-user-show', 'user_id', 'user_name', 'name'],
            'script_create' => ['script-show', 'script_id', 'script_name', 'name'],
            'skill_create' => ['skill-show', 'skill_id', 'skill_name', 'name'],
            'document_create' => ['document-show', 'document_id', 'document_name', 'name'],
            'update_display' => ['display-show', 'display_id', 'display_name', 'name'],
            'get_display' => ['display-show', 'display_id', 'display_name', 'name'],
        ];
        $spec = $map[$methodName] ?? null;
        if (! $spec) {
            return;
        }
        [$pageKey, $lockKey, $titleKey, $titleField] = $spec;
        if (! config('easy_mode.pages.'.$pageKey)) {
            return;
        }
        $this->lockToPage($conversation, $pageKey, $lockKey, (int) $row['id'], $row[$titleField] ?? $row['name'] ?? $row['title'] ?? null, $titleKey);
    }

    private function lockIdFromContext(array $page, array $context): ?int
    {
        $key = $page['lock_id'] ?? null;
        if (! $key) {
            return null;
        }
        $id = $context[$key] ?? $context['id'] ?? null;

        return $id ? (int) $id : null;
    }

    private function lockTitleFromContext(array $page, array $context): ?string
    {
        $key = $page['lock_title'] ?? null;
        if (! $key) {
            return $context['title'] ?? $context['name'] ?? null;
        }
        $title = $context[$key] ?? $context['title'] ?? $context['name'] ?? null;

        return $title ? (string) $title : null;
    }

    private function adoptConversation(Conversation $conversation, string $key, ?int $lockId, array $context): bool
    {
        $page = $this->page($key);
        $lockKey = $page['lock_id'] ?? null;
        $titleKey = $page['lock_title'] ?? null;
        $state = is_array($conversation->path_state) ? $conversation->path_state : [];
        $easy = is_array($state['easy_mode'] ?? null) ? $state['easy_mode'] : [];
        $existingId = ($lockKey && isset($easy[$lockKey])) ? (int) $easy[$lockKey] : 0;

        if ($lockId && $existingId && $existingId !== (int) $lockId) {
            return false;
        }
        if ($lockId && ! $existingId && $lockKey) {
            $this->lockToPage($conversation, $key, $lockKey, $lockId, $this->lockTitleFromContext($page, $context), $titleKey);

            return true;
        }
        if ($lockId && $existingId === (int) $lockId) {
            $easy['page'] = $key;
            $title = $this->lockTitleFromContext($page, $context);
            if ($title && $titleKey) {
                $easy[$titleKey] = $title;
            }
            $state['easy_mode'] = $easy;
            $conversation->path_state = $state;
            $conversation->save();

            return true;
        }
        if (! $lockId && $existingId) {
            return true;
        }

        return ($easy['page'] ?? $key) === $key;
    }

    private function surveySystemMessage(): string
    {
        return 'You build and send surveys for this user. Use tools. When they ask to open or work on an existing survey by name, call survey_list (or survey_get if you already know the id), then survey_get — the app opens that survey. Create only when they want a new one. After creating, add each question, create a campaign, and add contacts. When they want everyone in their list, call survey_campaign_contacts_add with all_directory_contacts true. When they say start, send, or launch, call survey_campaign_start with campaign_id and channel=email, sms, or phone — that is the first outreach and queues for approval. After that, email, SMS, and the call share the same answers. Do not use survey_start for launching. Adding contacts also may require approval — if a tool returns pending_approval, tell them it is waiting in the app approval queue and do not retry the same write. '
            .SurveyQuestionTypes::authoringAdvice()
            .' Keep replies short.';
    }
}
