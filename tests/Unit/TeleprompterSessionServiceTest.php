<?php

namespace Tests\Unit;

use App\Services\TeleprompterSessionService;
use PHPUnit\Framework\TestCase;

class TeleprompterSessionServiceTest extends TestCase
{
    public function test_clip_prompt_trims_and_caps_length(): void
    {
        $service = new TeleprompterSessionService();

        $this->assertSame('', $service->clipPrompt('  '));
        $this->assertSame('hello', $service->clipPrompt(' hello '));
        $this->assertSame(TeleprompterSessionService::PROMPT_LIMIT, mb_strlen($service->clipPrompt(str_repeat('a', 900))));
    }
}
