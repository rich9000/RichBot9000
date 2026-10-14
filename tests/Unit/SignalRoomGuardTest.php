<?php

namespace Tests\Unit;

use App\Support\SignalRoomGuard;
use PHPUnit\Framework\TestCase;

class SignalRoomGuardTest extends TestCase
{
    public function test_admin_room_is_allowed(): void
    {
        $this->assertTrue(SignalRoomGuard::allows(
            'admin-id',
            'RichBot9000Admin',
            'admin-id',
            'RichBot9000Admin',
            ['AiSolutionsKCOfficerChat']
        ));
    }

    public function test_officer_room_is_blocked_even_with_a_matching_id(): void
    {
        $this->assertFalse(SignalRoomGuard::allows(
            'admin-id',
            'AiSolutionsKCOfficerChat',
            'admin-id',
            'RichBot9000Admin',
            ['AiSolutionsKCOfficerChat']
        ));
    }

    public function test_configured_officer_room_name_is_blocked(): void
    {
        $this->assertFalse(SignalRoomGuard::allows(
            'officer-id',
            'AiSolutionsKCOfficerChat',
            'officer-id',
            'AiSolutionsKCOfficerChat',
            ['AiSolutionsKCOfficerChat']
        ));
    }

    public function test_other_group_ids_are_blocked(): void
    {
        $this->assertFalse(SignalRoomGuard::allows(
            'someone-else',
            'RichBot9000Admin',
            'admin-id',
            'RichBot9000Admin',
            ['AiSolutionsKCOfficerChat']
        ));
    }
}
