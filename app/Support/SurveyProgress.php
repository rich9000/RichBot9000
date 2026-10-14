<?php

namespace App\Support;

use App\Models\SurveyContact;
use App\Models\SurveyResponse;
use App\Support\SurveyQuestionTypes;

class SurveyProgress
{
    public static function responseFor(SurveyContact $surveyContact, bool $create = false): ?SurveyResponse
    {
        $open = SurveyResponse::query()
            ->where('survey_contact_id', $surveyContact->id)
            ->whereNull('completed_at')
            ->latest()
            ->first();
        if ($open) {
            return $open;
        }

        $done = SurveyResponse::query()
            ->where('survey_contact_id', $surveyContact->id)
            ->whereNotNull('completed_at')
            ->latest()
            ->first();
        if ($done) {
            return $done;
        }

        if (! $create) {
            return null;
        }

        $surveyContact->loadMissing('campaign');

        return SurveyResponse::create([
            'survey_id' => $surveyContact->campaign?->survey_id,
            'survey_campaign_id' => $surveyContact->survey_campaign_id,
            'survey_contact_id' => $surveyContact->id,
            'started_at' => now(),
        ]);
    }

    /**
     * Form values keyed by question id for the web take page.
     */
    public static function webAnswers(SurveyResponse $response, iterable $questions): array
    {
        $rows = $response->answers()->get()->keyBy(fn ($answer) => (int) ($answer->survey_question_id ?: $answer->question_id));
        $out = [];
        foreach ($questions as $question) {
            $id = (int) (is_array($question) ? ($question['id'] ?? 0) : $question->id);
            $out[$id] = self::webValue($question, $rows->get($id));
        }

        return $out;
    }

    public static function webValue(mixed $question, mixed $answer): mixed
    {
        $type = (string) (is_array($question) ? ($question['question_type'] ?? 'text') : ($question->question_type ?? 'text'));
        if (! $answer) {
            if (SurveyQuestionTypes::isInterview($type)) {
                return ['turns' => [], 'done' => false];
            }

            return $type === 'multiple_choice' ? [] : '';
        }

        $text = trim((string) ($answer->answer_text ?? ''));
        $data = $answer->answer_data;
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : $data;
        }

        if (SurveyQuestionTypes::isInterview($type)) {
            $turns = [];
            if (is_array($data) && isset($data['turns']) && is_array($data['turns'])) {
                $turns = array_values(array_filter(array_map(fn ($turn) => trim((string) $turn), $data['turns'])));
            } elseif ($text !== '') {
                $turns = preg_split("/\n\s*\n/", $text) ?: [$text];
            } elseif (is_array($data) && isset($data['summary'])) {
                $turns = [trim((string) $data['summary'])];
            }

            return ['turns' => array_values(array_filter($turns)), 'done' => count($turns) > 0];
        }

        if ($type === 'multiple_choice') {
            if (is_array($data) && array_is_list($data)) {
                return $data;
            }
            if ($text === '') {
                return [];
            }

            return array_values(array_filter(array_map('trim', explode(',', $text))));
        }

        if ($type === 'boolean') {
            $raw = is_string($data) || is_bool($data) || is_numeric($data) ? $data : $text;
            $token = SurveySkipLogic::normalizeToken('boolean', $raw);
            if ($token === 'yes') {
                return 'Yes';
            }
            if ($token === 'no') {
                return 'No';
            }

            return $text;
        }

        if (is_array($data) && array_is_list($data) && count($data) === 1) {
            return (string) $data[0];
        }

        return $text;
    }

    public static function firstUnansweredIndex(iterable $visibleQuestions, array $webAnswers): int
    {
        $i = 0;
        foreach ($visibleQuestions as $question) {
            $id = (int) (is_array($question) ? ($question['id'] ?? 0) : $question->id);
            $type = (string) (is_array($question) ? ($question['question_type'] ?? 'text') : ($question->question_type ?? 'text'));
            $value = $webAnswers[$id] ?? null;
            if (SurveyQuestionTypes::isInterview($type)) {
                if (! is_array($value) || empty($value['done']) || empty($value['turns'])) {
                    return $i;
                }
            } elseif (is_array($value)) {
                if ($value === []) {
                    return $i;
                }
            } elseif (trim((string) $value) === '') {
                return $i;
            }
            $i++;
        }

        return max(0, $i - 1);
    }
}
