<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\SurveyResponse;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SurveyResponseCompletionService
{
    public function queue(SurveyResponse $response): void
    {
        $response->loadMissing(['survey:id,take_assistant_id', 'campaign:id,take_assistant_id,survey_id']);
        if (! $this->resolvedTakeAssistant($response)) {
            return;
        }

        $id = (int) $response->id;
        $cmd = escapeshellarg(PHP_BINARY)
            .' '.escapeshellarg(base_path('artisan'))
            .' survey-takes:complete '.$id
            .' > /dev/null 2>&1 &';
        exec($cmd);
    }

    public function runDue(): int
    {
        $ran = 0;
        SurveyResponse::query()
            ->whereNotNull('completed_at')
            ->whereNull('take_run_at')
            ->where(function ($query) {
                $query->whereHas('survey', fn ($survey) => $survey->whereNotNull('take_assistant_id'))
                    ->orWhereHas('campaign', fn ($campaign) => $campaign->whereNotNull('take_assistant_id'));
            })
            ->orderBy('id')
            ->limit(25)
            ->get()
            ->each(function (SurveyResponse $response) use (&$ran) {
                if ($this->runIfReady($response)) {
                    $ran++;
                }
            });

        return $ran;
    }

    public function runIfReady(?SurveyResponse $response, bool $force = false): ?Conversation
    {
        if (! $response) {
            return null;
        }

        $reserved = false;
        DB::transaction(function () use ($response, $force, &$reserved) {
            $locked = SurveyResponse::query()->whereKey($response->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            $locked->loadMissing(['survey.takeAssistant', 'campaign.takeAssistant', 'survey:id,take_assistant_id,take_prompt,created_by,title']);
            if (! $this->resolvedTakeAssistant($locked)) {
                return;
            }
            if (! $force && $locked->take_run_at) {
                return;
            }
            if (! $force && ! $locked->completed_at) {
                return;
            }
            $locked->take_run_at = now();
            $locked->take_error = null;
            $locked->save();
            $reserved = true;
            $response->setRawAttributes($locked->getAttributes());
            $response->syncOriginal();
            $response->setRelation('survey', $locked->survey);
        });

        if (! $reserved) {
            return null;
        }

        try {
            $conversation = $this->execute($response);
            $response->take_conversation_id = $conversation->id;
            $response->take_error = null;
            $response->save();

            return $conversation;
        } catch (\Throwable $e) {
            Log::error('Survey take completion failed', [
                'response_id' => $response->id,
                'error' => $e->getMessage(),
            ]);
            $response->take_error = $e->getMessage();
            $response->save();

            return null;
        }
    }

    public function payload(SurveyResponse $response): array
    {
        $response->loadMissing([
            'survey:id,title,created_by',
            'survey.creator:id,name,email',
            'campaign:id,name,kind,status,created_by',
            'campaign.creator:id,name,email',
            'surveyContact.contactGroup.contact:id,email,phone',
            'answers.question:id,question_text,question_type',
        ]);

        $group = $response->surveyContact?->contactGroup;
        $contact = $group?->contact;
        $owner = $response->survey?->creator ?: $response->campaign?->creator;

        return [
            'survey' => [
                'id' => $response->survey_id,
                'title' => $response->survey?->title,
            ],
            'campaign' => [
                'id' => $response->survey_campaign_id,
                'name' => $response->campaign?->name,
                'kind' => $response->campaign?->kind,
            ],
            'owner' => [
                'id' => $owner?->id,
                'name' => $owner?->name,
                'email' => $owner?->email,
            ],
            'contact' => [
                'name' => $group?->name ?: ($contact?->email ?: $contact?->phone),
                'email' => $contact?->email,
                'phone' => $contact?->phone,
            ],
            'started_at' => optional($response->started_at)?->toIso8601String(),
            'completed_at' => optional($response->completed_at)?->toIso8601String(),
            'answers' => $response->answers->map(function ($answer) {
                $data = $answer->answer_data;
                if (is_array($data)) {
                    $data = implode(', ', $data);
                }

                return [
                    'question' => $answer->question?->question_text,
                    'answer' => $answer->answer_text ?: $data,
                ];
            })->values()->all(),
        ];
    }

    private function resolvedTakeAssistant(SurveyResponse $response): ?Assistant
    {
        $response->loadMissing(['campaign', 'survey']);

        return $response->campaign?->resolvedTakeAssistant()
            ?: $response->survey?->takeAssistant;
    }

    private function resolvedTakePrompt(SurveyResponse $response): ?string
    {
        $response->loadMissing(['campaign', 'survey']);
        if ($response->campaign) {
            return $response->campaign->resolvedTakePrompt();
        }

        return $response->survey?->take_prompt;
    }

    private function resolvedTakePlaybook(SurveyResponse $response): ?\App\Models\AiPlaybook
    {
        $response->loadMissing(['campaign.takePlaybook', 'survey.takePlaybook']);
        if ($response->campaign) {
            return $response->campaign->resolvedTakePlaybook();
        }

        return $response->survey?->takePlaybook;
    }

    private function execute(SurveyResponse $response): Conversation
    {
        $survey = $response->survey ?: $response->survey()->first();
        $assistant = $this->resolvedTakeAssistant($response);
        if (! $assistant) {
            throw new \RuntimeException('After-each-take assistant is missing.');
        }

        $owner = $survey?->creator ?: User::find($survey?->created_by);
        $prompt = trim((string) ($this->resolvedTakePrompt($response) ?? ''));
        if ($prompt === '') {
            $prompt = 'This person just finished the survey. Review their answers and do useful follow-up with your tools.';
        }

        $data = $this->payload($response);
        $playbook = $this->resolvedTakePlaybook($response);
        if ($playbook && $owner) {
            $result = app(AiJobService::class)->runPlaybook($owner, [
                'playbook' => $playbook->slug,
                'goal' => $prompt,
                'facts' => $data,
                'assistant_id' => $assistant->id,
            ], null, ['kind' => 'survey_take', 'id' => $response->id]);
            if (! ($result['success'] ?? false)) {
                throw new \RuntimeException($result['error'] ?? 'Playbook did not start.');
            }
            $conversation = Conversation::find($result['data']['conversation_id'] ?? 0);
            if (! $conversation) {
                throw new \RuntimeException('Playbook did not open a conversation.');
            }

            return $conversation;
        }
        $who = $data['contact']['name'] ?? 'someone';
        $userMessage = $prompt."\n\nThis person's survey results:\n".json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $conversation = Conversation::create([
            'title' => 'Take complete · '.($survey?->title ?: 'Survey').' · '.$who,
            'user_id' => $owner?->id,
            'type' => 'survey_take_complete',
            'status' => 'active',
            'assistant_id' => $assistant->id,
            'model_id' => $assistant->model_id,
            'system_message' => $assistant->system_message,
            'prompt' => $prompt,
            'path_state' => [
                'survey_take_complete' => [
                    'response_id' => $response->id,
                    'survey_id' => $response->survey_id,
                    'campaign_id' => $response->survey_campaign_id,
                ],
            ],
        ]);

        if ($assistant->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }
        $conversation->addMessage('user', $userMessage);

        app(AssistantChatService::class)->runTurn($conversation, $assistant, $owner);

        return $conversation->fresh();
    }
}
