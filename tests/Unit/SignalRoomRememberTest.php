<?php

namespace Tests\Unit;

use App\Services\SignalRoom;
use Tests\TestCase;

class SignalRoomRememberTest extends TestCase
{
    public function test_admin_room_text_is_stored_and_other_rooms_are_ignored(): void
    {
        $inbox = storage_path('app/signal/remember-test.jsonl');
        if (is_file($inbox)) {
            unlink($inbox);
        }
        config([
            'signal.inbox' => $inbox,
            'signal.group_id' => 'admin-id',
            'signal.group_name' => 'RichBot9000Admin',
            'signal.blocked_group_names' => ['AiSolutionsKCOfficerChat'],
        ]);

        $room = new SignalRoom;
        $stored = $room->remember([
            'jsonrpc' => '2.0',
            'method' => 'receive',
            'params' => [
                'envelope' => [
                    'sourceName' => 'Rich',
                    'dataMessage' => [
                        'timestamp' => 100,
                        'message' => 'Hello from the admin room',
                        'groupInfo' => [
                            'groupId' => 'admin-id',
                            'groupName' => 'RichBot9000Admin',
                        ],
                    ],
                ],
            ],
        ]);
        $ignored = $room->remember([
            'jsonrpc' => '2.0',
            'method' => 'receive',
            'params' => [
                'envelope' => [
                    'dataMessage' => [
                        'timestamp' => 101,
                        'message' => 'Officer chat',
                        'groupInfo' => [
                            'groupId' => 'officer-id',
                            'groupName' => 'AiSolutionsKCOfficerChat',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Hello from the admin room', $stored['message']);
        $this->assertNull($ignored);
        $lines = file($inbox, FILE_IGNORE_NEW_LINES);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Hello from the admin room', $lines[0]);
        $this->assertStringNotContainsString('Officer chat', $lines[0]);
        unlink($inbox);
    }
}
