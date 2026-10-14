<?php

namespace App\Services;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\SurveyCampaign;
use App\Models\SurveyContact;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SurveyCampaignCompletionService
{
    public function queue(SurveyCampaign $campaign, bool $force = false): void
    {
        $id = (int) $campaign->id;
        $forceFlag = $force ? ' --force' : '';
        $cmd = escapeshellarg(PHP_BINARY)
            .' '.escapeshellarg(base_path('artisan'))
            .' survey-campaigns:complete '.$id.$forceFlag
            .' > /dev/null 2>&1 &';
        exec($cmd);
    }

    public function runDue(): int
    {
        $ran = 0;
        SurveyCampaign::query()
            ->whereNull('completion_run_at')
            ->where(function ($query) {
                $query->whereNotNull('completion_assistant_id')
                    ->orWhereHas('survey', fn ($survey) => $survey->whereNotNull('completion_assistant_id'));
            })
            ->orderBy('id')
            ->get()
            ->each(function (SurveyCampaign $campaign) use (&$ran) {
                if ($this->runIfReady($campaign)) {
                    $ran++;
                }
            });

        return $ran;
    }

    public function runIfReady(?SurveyCampaign $campaign, bool $force = false): ?Conversation
    {
        if (! $campaign) {
            return null;
        }

        $reserved = false;
        DB::transaction(function () use ($campaign, $force, &$reserved) {
            $locked = SurveyCampaign::query()->whereKey($campaign->id)->lockForUpdate()->first();
            if (! $locked || ! $locked->resolvedCompletionAssistant()) {
                return;
            }
            if (! $force && $locked->completion_run_at) {
                return;
            }
            if (! $force && ! $this->isFinished($locked)) {
                $this->syncStatus($locked);

                return;
            }
            $locked->completion_run_at = now();
            $locked->completion_error = null;
            $locked->save();
            $reserved = true;
            $campaign->setRawAttributes($locked->getAttributes());
            $campaign->syncOriginal();
        });

        if (! $reserved) {
            return null;
        }

        try {
            $this->syncStatus($campaign);
            $conversation = $this->execute($campaign);
            $campaign->completion_conversation_id = $conversation->id;
            $campaign->completion_error = null;
            $campaign->save();

            return $conversation;
        } catch (\Throwable $e) {
            Log::error('Survey campaign completion failed', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
            $campaign->completion_error = $e->getMessage();
            $campaign->save();

            return null;
        }
    }

    public function isFinished(SurveyCampaign $campaign): bool
    {
        if ($campaign->status === 'completed') {
            return $campaign->surveyContacts()->exists();
        }
        $total = $campaign->surveyContacts()->count();
        if ($total < 1) {
            return false;
        }

        return $campaign->surveyContacts()->where('status', '!=', 'completed')->doesntExist();
    }

    public function syncStatus(SurveyCampaign $campaign): void
    {
        $total = $campaign->surveyContacts()->count();
        if ($total < 1) {
            return;
        }
        $pending = $campaign->surveyContacts()->where('status', '!=', 'completed')->exists();
        if (! $pending && $campaign->status !== 'completed') {
            $campaign->status = 'completed';
            $campaign->save();
        }
    }

    public function resultsPayload(SurveyCampaign $campaign): array
    {
        $campaign->loadMissing(['survey.questions', 'creator:id,name,email']);
        $contacts = $campaign->surveyContacts()
            ->with(['contactGroup.contact:id,email,phone'])
            ->get()
            ->map(function (SurveyContact $row) {
                $contact = $row->contactGroup?->contact;

                return [
                    'id' => $row->id,
                    'status' => $row->status,
                    'name' => $row->contactGroup?->name ?: ($contact?->email ?: $contact?->phone),
                    'email' => $contact?->email,
                    'phone' => $contact?->phone,
                    'completed_at' => optional($row->completed_at)?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $responses = $campaign->responses()
            ->with(['surveyContact.contactGroup.contact:id,email,phone', 'answers.question'])
            ->orderBy('id')
            ->get()
            ->map(function ($response) {
                $group = $response->surveyContact?->contactGroup;
                $contact = $group?->contact;

                return [
                    'id' => $response->id,
                    'contact' => $group?->name ?: ($contact?->email ?: $contact?->phone),
                    'email' => $contact?->email,
                    'phone' => $contact?->phone,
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
            })
            ->values()
            ->all();

        return [
            'survey' => [
                'id' => $campaign->survey_id,
                'title' => $campaign->survey?->title,
            ],
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'kind' => $campaign->kind,
                'status' => $campaign->status,
            ],
            'owner' => [
                'id' => $campaign->created_by,
                'name' => $campaign->creator?->name,
                'email' => $campaign->creator?->email,
            ],
            'contacts' => $contacts,
            'responses' => $responses,
        ];
    }

    private function execute(SurveyCampaign $campaign): Conversation
    {
        $assistant = $campaign->resolvedCompletionAssistant();
        if (! $assistant) {
            throw new \RuntimeException('Completion assistant is missing.');
        }

        $user = $campaign->creator ?: User::find($campaign->created_by);
        $prompt = trim((string) $campaign->resolvedCompletionPrompt());
        if ($prompt === '') {
            $prompt = 'This survey campaign just finished. Review the results and do useful follow-up with your tools (summarize, email, or act on the answers).';
        }

        $data = $this->resultsPayload($campaign);
        $playbook = $campaign->resolvedCompletionPlaybook();
        if ($playbook && $user) {
            $result = app(AiJobService::class)->runPlaybook($user, [
                'playbook' => $playbook->slug,
                'goal' => $prompt,
                'facts' => $data,
                'assistant_id' => $assistant->id,
            ], null, ['kind' => 'survey_campaign', 'id' => $campaign->id]);
            if (! ($result['success'] ?? false)) {
                throw new \RuntimeException($result['error'] ?? 'Playbook did not start.');
            }
            $conversation = Conversation::find($result['data']['conversation_id'] ?? 0);
            if (! $conversation) {
                throw new \RuntimeException('Playbook did not open a conversation.');
            }

            return $conversation;
        }
        $userMessage = $prompt."\n\nCampaign results:\n".json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $conversation = Conversation::create([
            'title' => 'Campaign complete · '.($campaign->name ?: 'Survey').' #'.$campaign->id,
            'user_id' => $user?->id,
            'type' => 'survey_campaign_complete',
            'status' => 'active',
            'assistant_id' => $assistant->id,
            'model_id' => $assistant->model_id,
            'system_message' => $assistant->system_message,
            'prompt' => $prompt,
            'path_state' => [
                'survey_campaign_complete' => [
                    'campaign_id' => $campaign->id,
                    'survey_id' => $campaign->survey_id,
                ],
            ],
        ]);

        if ($assistant->system_message) {
            $conversation->addMessage('system', $assistant->system_message);
        }
        $conversation->addMessage('user', $userMessage);

        app(AssistantChatService::class)->runTurn($conversation, $assistant, $user);

        return $conversation->fresh();
    }
}
