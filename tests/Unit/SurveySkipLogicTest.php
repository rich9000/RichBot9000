<?php

namespace Tests\Unit;

use App\Support\SurveySkipLogic;
use PHPUnit\Framework\TestCase;

class SurveySkipLogicTest extends TestCase
{
    public function test_unconditional_questions_are_shown(): void
    {
        $questions = [
            ['id' => 1, 'question_text' => 'Name?', 'question_type' => 'text', 'show_if_question_id' => null, 'show_if_answer' => null],
        ];

        $this->assertTrue(SurveySkipLogic::isShown($questions[0], $questions, []));
    }

    public function test_follow_up_waits_for_matching_yes(): void
    {
        $questions = [
            ['id' => 1, 'question_text' => 'Willing to help?', 'question_type' => 'boolean', 'show_if_question_id' => null, 'show_if_answer' => null],
            ['id' => 2, 'question_text' => 'How many hours?', 'question_type' => 'text', 'show_if_question_id' => 1, 'show_if_answer' => 'Yes'],
            ['id' => 3, 'question_text' => 'Why not?', 'question_type' => 'text', 'show_if_question_id' => 1, 'show_if_answer' => 'No'],
        ];

        $this->assertFalse(SurveySkipLogic::isShown($questions[1], $questions, []));
        $this->assertTrue(SurveySkipLogic::isShown($questions[1], $questions, [1 => ['text' => 'Yes']]));
        $this->assertFalse(SurveySkipLogic::isShown($questions[1], $questions, [1 => ['text' => 'No']]));
        $this->assertTrue(SurveySkipLogic::isShown($questions[2], $questions, [1 => ['text' => 'no']]));
        $this->assertSame([1, 2], SurveySkipLogic::visible($questions, [1 => 'yeah'])->pluck('id')->all());
        $this->assertSame([1, 3], SurveySkipLogic::visible($questions, [1 => ['text' => 'No']])->pluck('id')->all());
    }

    public function test_multiple_choice_matches_selected_option(): void
    {
        $questions = [
            ['id' => 1, 'question_text' => 'Help with?', 'question_type' => 'multiple_choice', 'show_if_question_id' => null, 'show_if_answer' => null],
            ['id' => 2, 'question_text' => 'Cooking details', 'question_type' => 'text', 'show_if_question_id' => 1, 'show_if_answer' => 'Cooking'],
        ];

        $this->assertTrue(SurveySkipLogic::isShown($questions[1], $questions, [1 => ['data' => ['Cleanup', 'Cooking']]]));
        $this->assertFalse(SurveySkipLogic::isShown($questions[1], $questions, [1 => ['data' => ['Cleanup']]]));
    }

    public function test_nested_follow_up_requires_parent_chain(): void
    {
        $questions = [
            ['id' => 1, 'question_type' => 'boolean', 'show_if_question_id' => null, 'show_if_answer' => null],
            ['id' => 2, 'question_type' => 'text', 'show_if_question_id' => 1, 'show_if_answer' => 'Yes'],
            ['id' => 3, 'question_type' => 'text', 'show_if_question_id' => 2, 'show_if_answer' => 'Cooking'],
        ];

        $this->assertFalse(SurveySkipLogic::isShown($questions[2], $questions, [2 => ['text' => 'Cooking']]));
        $this->assertTrue(SurveySkipLogic::isShown($questions[2], $questions, [
            1 => ['text' => 'Yes'],
            2 => ['text' => 'Cooking'],
        ]));
    }
}
