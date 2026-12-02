<?php

namespace App\Support;

class SurveyQuestionTypes
{
    public const DISCUSSION = 'discussion';
    public const REPEATABLE = 'repeatable';

    public static function allowed(): array
    {
        return [
            'text',
            'paragraph',
            'single_choice',
            'multiple_choice',
            'boolean',
            'rating',
            'date',
            self::DISCUSSION,
            self::REPEATABLE,
        ];
    }

    public static function normalize(?string $type): string
    {
        $type = strtolower(trim((string) $type));

        return match ($type) {
            'topic', 'discuss', 'open_discussion' => self::DISCUSSION,
            'loop', 'repeat', 'repeating', 'repeatable_question' => self::REPEATABLE,
            'yes_no', 'yesno', 'yn' => 'boolean',
            'short_answer', 'short', 'email', 'tel' => 'text',
            'textarea', 'long_text', 'long' => 'paragraph',
            default => $type !== '' ? $type : 'text',
        };
    }

    public static function isDiscussion(?string $type): bool
    {
        return self::normalize($type) === self::DISCUSSION;
    }

    public static function isRepeatable(?string $type): bool
    {
        return self::normalize($type) === self::REPEATABLE;
    }

    public static function isInterview(?string $type): bool
    {
        return self::isDiscussion($type) || self::isRepeatable($type);
    }

    public static function hasOtherOption(mixed $options): bool
    {
        foreach (self::probes($options) as $option) {
            if (preg_match('/^other$/i', $option)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep the words that follow an Other choice, such as "Other: chicken noodle soup".
     */
    public static function otherText(mixed $options, string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || ! self::hasOtherOption($options)) {
            return null;
        }
        if (preg_match('/^other$/i', $raw)) {
            return 'Other';
        }
        if (preg_match('/^other\b\s*[:\-]\s*(.+)$/i', $raw, $match)) {
            return 'Other: '.trim($match[1]);
        }

        return null;
    }

    public static function unmatchedAsOther(mixed $options, string $raw): ?string
    {
        $explicit = self::otherText($options, $raw);
        if ($explicit) {
            return $explicit;
        }
        $raw = trim($raw);
        if ($raw === '' || ! self::hasOtherOption($options)) {
            return null;
        }

        return 'Other: '.$raw;
    }

    public static function probes(mixed $options): array
    {
        $options = self::parseOptions($options) ?? [];
        if ($options === []) {
            return [];
        }
        if (isset($options['probes']) && is_array($options['probes'])) {
            return array_values(array_filter(array_map(fn ($value) => trim((string) $value), $options['probes'])));
        }
        if (array_is_list($options)) {
            return array_values(array_filter(array_map(fn ($value) => is_array($value) ? '' : trim((string) $value), $options)));
        }

        return [];
    }

    public static function parseOptions(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw)) {
            return null;
        }
        $text = trim($raw);
        if ($text === '') {
            return null;
        }
        $json = json_decode($text, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
            return $json;
        }
        if (str_contains($text, "\n")) {
            return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $text) ?: []), fn ($value) => $value !== ''));
        }

        return array_values(array_filter(array_map('trim', explode(',', $text)), fn ($value) => $value !== ''));
    }

    public static function answerText(mixed $answerData, ?string $fallback = null): ?string
    {
        if (is_string($fallback) && trim($fallback) !== '') {
            return $fallback;
        }
        if (is_string($answerData) && trim($answerData) !== '') {
            return $answerData;
        }
        if (! is_array($answerData)) {
            return $fallback;
        }
        if (isset($answerData['turns']) && is_array($answerData['turns'])) {
            return implode("\n\n", array_map('strval', $answerData['turns']));
        }
        if (isset($answerData['summary'])) {
            return (string) $answerData['summary'];
        }
        if (array_is_list($answerData)) {
            return implode(', ', array_map(fn ($value) => is_scalar($value) ? (string) $value : json_encode($value), $answerData));
        }

        return json_encode($answerData);
    }

    public static function toolTypeDescription(): string
    {
        return 'text, paragraph, single_choice, multiple_choice, boolean, rating, date, discussion, or repeatable. '
            .'discussion: talk through a topic, ask follow-ups, then keep asking until they confirm it was fully covered. '
            .'repeatable: ask the same question in a loop for each item until they say that is all. '
            .'For discussion or repeatable, options may be follow-up prompts (JSON array, or CSV / one per line). '
            .'Use show_if_question_id and show_if_answer to ask a question only after an earlier answer, for example Yes.';
    }

    public static function authoringAdvice(): string
    {
        return 'When building a survey, pick the right question_type. Use discussion for “talk about X until they are satisfied.” '
            .'Use repeatable for “list each X / keep asking until they have no more.” '
            .'Put optional follow-up prompts in options. Regular questions stay a single answer; discussion and repeatable are conversational loops stored as one answer. '
            .'For branching, create the parent question first, then add follow-ups with show_if_question_id set to that question’s id and show_if_answer set to Yes, No, or a choice option. Different answers can unlock different follow-ups. Do not make those follow-ups always-on.';
    }

    public static function interviewInstructions(string $type, array $probes = []): string
    {
        if (self::isDiscussion($type)) {
            $probe = $probes
                ? ' Cover these points if they have not come up yet: '.implode('; ', $probes).'.'
                : '';

            return 'This is a discussion question. Discuss the topic naturally and ask follow-ups.'.$probe
                .' When they seem finished, ask if they are happy that this was fully discussed. If they want to add more, continue.'
                .' Only call survey_answer_submit once they confirm they are done, with a full summary of the discussion.';
        }
        if (self::isRepeatable($type)) {
            return 'This is a repeatable question. Ask it for the first item. After each answer, ask if there is another.'
                .' Keep looping until they say that is all. Then call survey_answer_submit once with every item listed.';
        }

        return '';
    }
}
