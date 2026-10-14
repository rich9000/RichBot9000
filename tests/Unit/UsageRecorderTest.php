<?php

namespace Tests\Unit;

use App\Services\UsageRecorder;
use PHPUnit\Framework\TestCase;

class UsageRecorderTest extends TestCase
{
    public function test_normalize_maps_prompt_and_completion_tokens(): void
    {
        $this->assertSame([
            'input_tokens' => 10,
            'output_tokens' => 5,
            'total_tokens' => 15,
        ], UsageRecorder::normalizeOpenAiUsage([
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
            'total_tokens' => 15,
        ]));
    }

    public function test_normalize_accepts_input_output_keys(): void
    {
        $this->assertSame([
            'input_tokens' => 3,
            'output_tokens' => 7,
            'total_tokens' => 10,
        ], UsageRecorder::normalizeOpenAiUsage([
            'input_tokens' => 3,
            'output_tokens' => 7,
        ]));
    }

    public function test_normalize_sums_token_details(): void
    {
        $this->assertSame([
            'input_tokens' => 10,
            'output_tokens' => 4,
            'total_tokens' => 14,
        ], UsageRecorder::normalizeOpenAiUsage([
            'input_token_details' => ['text_tokens' => 8, 'audio_tokens' => 2],
            'output_token_details' => ['text_tokens' => 4],
        ]));
    }

    public function test_normalize_rejects_non_arrays(): void
    {
        $this->assertSame([
            'input_tokens' => null,
            'output_tokens' => null,
            'total_tokens' => null,
        ], UsageRecorder::normalizeOpenAiUsage(null));
    }
}
