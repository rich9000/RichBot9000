<?php

namespace App\Support;

use Illuminate\Support\Collection;

class SurveySkipLogic
{
    public static function questionIdToolHelp(): string
    {
        return 'Optional. Only ask this question if that earlier question was answered with show_if_answer. Use for follow-ups, for example: if they said yes, ask what they want to help with.';
    }

    public static function answerToolHelp(): string
    {
        return 'Answer that unlocks this question. For yes/no use Yes or No. For choices, the option text. Comma-separated matches any of those values.';
    }

    public static function mapFromAnswerModels(iterable $answers): array
    {
        $map = [];
        foreach ($answers as $answer) {
            $id = (int) ($answer->survey_question_id ?: $answer->question_id);
            if ($id < 1) {
                continue;
            }
            $map[$id] = [
                'text' => $answer->answer_text,
                'data' => $answer->answer_data,
            ];
        }

        return $map;
    }

    public static function mapFromTakePayload(array $answers): array
    {
        $map = [];
        foreach ($answers as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = (int) ($row['question_id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $map[$id] = [
                'text' => $row['answer_text'] ?? null,
                'data' => $row['answer_data'] ?? null,
            ];
        }

        return $map;
    }

    /**
     * @param  iterable<int, mixed>  $questions
     */
    public static function isShown(mixed $question, iterable $questions, array $answersById, array $seen = []): bool
    {
        $parentId = (int) self::attr($question, 'show_if_question_id');
        if ($parentId < 1) {
            return true;
        }

        $id = (int) self::attr($question, 'id');
        if ($id > 0) {
            if (isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
        }
        if ($id > 0 && $parentId === $id) {
            return false;
        }

        $parent = self::findQuestion($questions, $parentId);
        if (! $parent) {
            return false;
        }
        if (! self::isShown($parent, $questions, $answersById, $seen)) {
            return false;
        }

        $answer = $answersById[$parentId] ?? null;
        if (! self::hasAnswerValue($answer)) {
            return false;
        }

        $expected = trim((string) self::attr($question, 'show_if_answer'));
        if ($expected === '') {
            return true;
        }

        return self::answerMatches($parent, $answer, $expected);
    }

    /**
     * @param  iterable<int, mixed>  $questions
     * @return Collection<int, mixed>
     */
    public static function visible(iterable $questions, array $answersById): Collection
    {
        $list = Collection::make($questions)->values();

        return $list->filter(fn ($question) => self::isShown($question, $list, $answersById))->values();
    }

    public static function answerMatches(mixed $parent, mixed $answer, string $expected): bool
    {
        $type = (string) self::attr($parent, 'question_type');
        $have = self::tokensFor($type, $answer);
        if ($have === []) {
            return false;
        }
        $want = array_values(array_filter(array_map(
            fn ($value) => self::normalizeToken($type, $value),
            preg_split('/\s*,\s*/', $expected) ?: []
        )));
        if ($want === []) {
            return true;
        }

        return count(array_intersect($want, $have)) > 0;
    }

    public static function hasAnswerValue(mixed $answer): bool
    {
        if ($answer === null || $answer === '' || $answer === []) {
            return false;
        }
        if (is_bool($answer) || is_int($answer) || is_float($answer)) {
            return true;
        }
        if (is_string($answer)) {
            return trim($answer) !== '';
        }
        if (! is_array($answer)) {
            return true;
        }
        if (array_key_exists('text', $answer) || array_key_exists('data', $answer)) {
            $data = $answer['data'] ?? null;
            $text = $answer['text'] ?? null;
            if (is_array($data) && isset($data['turns']) && is_array($data['turns'])) {
                return count(array_filter($data['turns'], fn ($turn) => trim((string) $turn) !== '')) > 0
                    || trim((string) $text) !== '';
            }
            if (is_array($data) && $data !== [] && array_is_list($data)) {
                return count($data) > 0;
            }
            if (is_bool($data) || is_int($data) || is_float($data)) {
                return true;
            }
            if (is_string($data) && trim($data) !== '') {
                return true;
            }

            return trim((string) $text) !== '';
        }
        if (isset($answer['turns']) && is_array($answer['turns'])) {
            return count(array_filter($answer['turns'], fn ($turn) => trim((string) $turn) !== '')) > 0;
        }
        if (array_is_list($answer)) {
            return count($answer) > 0;
        }

        return true;
    }

    public static function tokensFor(string $type, mixed $answer): array
    {
        $type = SurveyQuestionTypes::normalize($type);
        $values = self::rawValues($answer);
        $tokens = [];
        foreach ($values as $value) {
            $token = self::normalizeToken($type, $value);
            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }

    public static function normalizeToken(string $type, mixed $value): string
    {
        if (is_bool($value)) {
            $raw = $value ? 'yes' : 'no';
        } else {
            $raw = strtolower(trim((string) $value));
        }
        if ($raw === '') {
            return '';
        }
        if (SurveyQuestionTypes::normalize($type) === 'boolean') {
            if (in_array($raw, ['yes', 'y', 'true', '1', 'yeah', 'yep', 'sure'], true)) {
                return 'yes';
            }
            if (in_array($raw, ['no', 'n', 'false', '0', 'nope', 'nah'], true)) {
                return 'no';
            }
        }

        return $raw;
    }

    public static function conditionError(
        iterable $questions,
        mixed $parentId,
        mixed $currentId = null,
        mixed $currentOrder = null
    ): ?string {
        $parentId = (int) $parentId;
        if ($parentId < 1) {
            return null;
        }
        $parent = self::findQuestion($questions, $parentId);
        if (! $parent) {
            return 'Follow-up questions must point at another question in this survey.';
        }
        if ($currentId && (int) $currentId === $parentId) {
            return 'A question cannot depend on itself.';
        }
        $parentOrder = self::attr($parent, 'order');
        if ($currentOrder !== null && $parentOrder !== null && (int) $parentOrder >= (int) $currentOrder) {
            return 'Follow-up questions must depend on an earlier question.';
        }

        return null;
    }

    public static function label(mixed $question, iterable $questions): ?string
    {
        $parentId = (int) self::attr($question, 'show_if_question_id');
        if ($parentId < 1) {
            return null;
        }
        $parent = self::findQuestion($questions, $parentId);
        $parentText = $parent
            ? trim((string) self::attr($parent, 'question_text'))
            : 'an earlier question';
        if (strlen($parentText) > 48) {
            $parentText = substr($parentText, 0, 45).'…';
        }
        $expected = trim((string) self::attr($question, 'show_if_answer'));
        if ($expected === '') {
            return 'Only if they answer: '.$parentText;
        }

        return 'Only if “'.$parentText.'” is '.$expected;
    }

    private static function rawValues(mixed $answer): array
    {
        if ($answer === null || $answer === '') {
            return [];
        }
        if (is_bool($answer) || is_int($answer) || is_float($answer) || is_string($answer)) {
            return [$answer];
        }
        if (! is_array($answer)) {
            return [];
        }
        if (array_key_exists('text', $answer) || array_key_exists('data', $answer)) {
            $data = $answer['data'] ?? null;
            $text = $answer['text'] ?? null;
            if (is_array($data) && array_is_list($data)) {
                return $data;
            }
            if (is_array($data) && isset($data['turns']) && is_array($data['turns'])) {
                return array_filter(array_merge([(string) $text], $data['turns']));
            }
            if ($data !== null && $data !== '') {
                return [$data];
            }

            return $text === null || $text === '' ? [] : [$text];
        }
        if (array_is_list($answer)) {
            return $answer;
        }
        if (isset($answer['turns']) && is_array($answer['turns'])) {
            return $answer['turns'];
        }
        if (isset($answer['summary'])) {
            return [$answer['summary']];
        }

        return [];
    }

    private static function findQuestion(iterable $questions, int $id): mixed
    {
        foreach ($questions as $question) {
            if ((int) self::attr($question, 'id') === $id) {
                return $question;
            }
        }

        return null;
    }

    private static function attr(mixed $question, string $key): mixed
    {
        if (is_array($question)) {
            return $question[$key] ?? null;
        }

        return $question->{$key} ?? null;
    }
}
