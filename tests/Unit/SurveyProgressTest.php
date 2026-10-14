<?php

namespace Tests\Unit;

use App\Support\SurveyProgress;
use App\Support\SurveyQuestionTypes;
use PHPUnit\Framework\TestCase;

class SurveyProgressTest extends TestCase
{
    public function test_boolean_phone_answer_seeds_web_yes(): void
    {
        $question = (object) ['id' => 1, 'question_type' => 'boolean'];
        $answer = (object) ['answer_text' => 'yeah', 'answer_data' => null];

        $this->assertSame('Yes', SurveyProgress::webValue($question, $answer));
    }

    public function test_interview_turns_seed_as_done(): void
    {
        $question = (object) ['id' => 2, 'question_type' => 'discussion'];
        $answer = (object) [
            'answer_text' => 'First thought',
            'answer_data' => ['mode' => 'discussion', 'turns' => ['First thought', 'More']],
        ];

        $this->assertSame(
            ['turns' => ['First thought', 'More'], 'done' => true],
            SurveyProgress::webValue($question, $answer)
        );
        $this->assertTrue(SurveyQuestionTypes::isInterview('discussion'));
    }
}
