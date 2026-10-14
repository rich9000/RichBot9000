<?php

namespace Tests\Unit;

use App\Models\SignalServer;
use PHPUnit\Framework\TestCase;

class SignalServerHandleTest extends TestCase
{
    public function test_easy_mode_replies_are_not_handled_again(): void
    {
        $server = new SignalServer([
            'status' => 'active',
            'sender_name' => 'Easy mode',
        ]);

        $this->assertFalse($server->shouldHandle('Easy mode: On it.'));
        $this->assertFalse($server->shouldHandle('Richbot: Signal room is connected.'));
        $this->assertTrue($server->shouldHandle('How many users do we have?'));
    }

    public function test_paused_rooms_do_not_listen(): void
    {
        $server = new SignalServer([
            'status' => 'paused',
            'sender_name' => 'Easy mode',
        ]);

        $this->assertFalse($server->shouldHandle('Hello'));
    }
}
