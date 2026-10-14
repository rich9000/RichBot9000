<?php

namespace Tests\Unit;

use App\Models\Conversation;
use App\Models\User;
use App\Services\SignalRelay;
use App\Services\SignalRoom;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class SignalRelayTest extends TestCase
{
    public function test_send_prefixes_the_name_and_stays_on_the_admin_room(): void
    {
        config([
            'signal.group_id' => 'admin-id',
            'signal.group_name' => 'RichBot9000Admin',
            'signal.blocked_group_names' => ['AiSolutionsKCOfficerChat'],
        ]);

        $room = $this->getMockBuilder(SignalRoom::class)->onlyMethods(['rpc'])->getMock();
        $room->expects($this->once())->method('rpc')->with('send', $this->callback(function ($params) {
            return ($params['groupId'] ?? '') === 'admin-id'
                && ($params['message'] ?? '') === 'Claire: hello';
        }))->willReturn([]);

        $room->send('hello', 'Claire');
    }

    public function test_send_refuses_the_officer_room(): void
    {
        config([
            'signal.group_id' => 'officer-id',
            'signal.group_name' => 'AiSolutionsKCOfficerChat',
            'signal.blocked_group_names' => ['AiSolutionsKCOfficerChat'],
        ]);

        $room = $this->getMockBuilder(SignalRoom::class)->onlyMethods(['rpc'])->getMock();
        $room->expects($this->never())->method('rpc');

        $this->expectException(RuntimeException::class);
        $room->send('hello', 'Richbot');
    }

    public function test_only_one_conversation_is_attached_and_inbound_lands_there(): void
    {
        $userId = User::query()->value('id');
        $this->assertNotNull($userId);

        config(['signal.append_in_tests' => true]);
        DB::beginTransaction();
        try {
            $first = Conversation::create([
                'user_id' => $userId,
                'title' => 'signal-relay-test-a',
                'type' => 'chat',
                'status' => 'active',
            ]);
            $second = Conversation::create([
                'user_id' => $userId,
                'title' => 'signal-relay-test-b',
                'type' => 'chat',
                'status' => 'active',
            ]);
            $relay = app(SignalRelay::class);
            $relay->attach($first);
            $relay->attach($second->fresh());

            $this->assertFalse((bool) $first->fresh()->signal_relay);
            $this->assertTrue((bool) $second->fresh()->signal_relay);

            $relay->appendInbound([
                'message' => 'Hello from the admin room',
                'source' => 'Rich',
                'timestamp' => 'relay-test-'.uniqid(),
            ]);

            $this->assertSame(0, $first->messages()->count());
            $this->assertSame('Rich: Hello from the admin room', $second->messages()->first()->content);

            $relay->detach($second->fresh());
            $this->assertFalse((bool) $second->fresh()->signal_relay);
            $this->assertSame(0, Conversation::query()->where('signal_relay', true)->whereIn('id', [$first->id, $second->id])->count());
        } finally {
            DB::rollBack();
        }
    }
}
