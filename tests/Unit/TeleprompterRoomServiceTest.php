<?php

namespace Tests\Unit;

use App\Services\TeleprompterRoomService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class TeleprompterRoomServiceTest extends TestCase
{
    private TeleprompterRoomService $rooms;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->rooms = new TeleprompterRoomService();
    }

    public function test_minted_code_is_six_chars_without_ambiguous_glyphs(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $code = $this->rooms->mintCode();
            $this->assertSame(TeleprompterRoomService::CODE_LENGTH, strlen($code));
            $this->assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{6}$/', $code);
            $this->assertStringNotContainsString('0', $code);
            $this->assertStringNotContainsString('O', $code);
            $this->assertStringNotContainsString('I', $code);
            $this->assertStringNotContainsString('1', $code);
        }
    }

    public function test_create_room_makes_a_new_session_each_time(): void
    {
        $first = $this->rooms->createRoom(9, false, 'Speech A');
        $second = $this->rooms->createRoom(9, false, 'Speech B');

        $this->assertNotSame($first['code'], $second['code']);
        $this->assertSame('host', $first['role']);
        $this->assertSame('Speech A', $first['name']);
        $this->assertSame('tp_'.$first['code'], $first['room']);

        $list = $this->rooms->listForUser(9);
        $this->assertCount(2, $list);
        $this->assertTrue($list[0]['host_online']);
        $this->assertSame([], $this->rooms->listForUser(8));
    }

    public function test_refresh_replaces_the_old_code(): void
    {
        $first = $this->rooms->createRoom(4, false, 'Talk');
        $second = $this->rooms->createRoom(4, true, 'Talk', $first['code']);

        $this->assertNotSame($first['code'], $second['code']);
        $this->assertCount(1, $this->rooms->listForUser(4));
        $this->expectException(RuntimeException::class);
        $this->rooms->join($first['code'], 4);
    }

    public function test_join_issues_a_control_ticket_for_the_owner(): void
    {
        $host = $this->rooms->createRoom(3, false, 'Notes');
        $control = $this->rooms->join(' '.$host['code'].' ', 3);

        $this->assertSame($host['code'], $control['code']);
        $this->assertSame($host['room'], $control['room']);
        $this->assertSame('control', $control['role']);
        $this->assertSame('Notes', $control['name']);

        $payload = $this->rooms->ticketPayload($control['ticket']);
        $this->assertSame('control', $payload['role']);
        $this->assertSame($host['room'], $payload['room']);
        $this->assertSame(3, $payload['user_id']);
    }

    public function test_join_rejects_another_users_code(): void
    {
        $host = $this->rooms->createRoom(3);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('That control code is not active.');
        $this->rooms->join($host['code'], 99);
    }

    public function test_join_miss_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('That control code is not active.');
        $this->rooms->join('ABCDEF', 3);
    }

    public function test_offline_flag_is_visible_in_the_list(): void
    {
        $host = $this->rooms->createRoom(5, false, 'Stage');
        $this->rooms->markHostOffline($host['code']);
        $this->rooms->updateState($host['code'], 2, 10, 'Stage copy');

        $row = $this->rooms->listForUser(5)[0];
        $this->assertFalse($row['host_online']);
        $this->assertSame(2, $row['index']);
        $this->assertSame(10, $row['total']);
        $this->assertSame('Stage copy', $row['name']);
    }

    public function test_normalize_code_strips_noise(): void
    {
        $this->assertSame('AB2DEF', $this->rooms->normalizeCode(' ab-2def '));
    }
}
