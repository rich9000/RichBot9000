<?php

namespace Tests\Feature;

use App\Console\Commands\BareWebsocketRelayV2;
use React\EventLoop\Loop;
use Tests\TestCase;

class RelayHangupTest extends TestCase
{
    public function test_hangup_waits_for_queued_goodbye_audio(): void
    {
        $relay = new BareWebsocketRelayV2();
        $sent = new \ArrayObject();
        $bare = new class($sent) {
            public function __construct(private \ArrayObject $sent) {}

            public function send($msg): void
            {
                $this->sent[] = [microtime(true), json_decode($msg, true)['type'] ?? null];
            }
        };
        $loop = Loop::get();
        $this->poke($relay, 'loop', $loop);
        $this->poke($relay, 'bareConn', $bare);
        $this->poke($relay, 'room', 'test-room');

        // One second of 8 kHz mu-law audio, sent all at once like OpenAI does.
        $this->invoke($relay, 'trackPlayback', base64_encode(str_repeat("\xFF", 8000)));
        $start = microtime(true);
        $this->invoke($relay, 'requestEndCall');
        $this->invoke($relay, 'requestEndCall');

        $loop->addTimer(3.0, fn () => $loop->stop());
        $loop->run();

        $ends = array_values(array_filter($sent->getArrayCopy(), fn ($row) => $row[1] === 'end_call'));
        $this->assertCount(1, $ends);
        $waited = $ends[0][0] - $start;
        $this->assertGreaterThan(1.5, $waited, 'Hung up before the goodbye finished playing.');
        $this->assertLessThan(2.5, $waited);
    }

    public function test_an_interrupt_drops_queued_audio_so_hangup_is_quick(): void
    {
        $relay = new BareWebsocketRelayV2();
        $this->invoke($relay, 'trackPlayback', base64_encode(str_repeat("\xFF", 80000)));
        $this->assertGreaterThan(microtime(true) + 9, $this->peek($relay, 'playbackEndsAt'));

        $this->invoke($relay, 'handleUserInterrupt');

        $this->assertLessThanOrEqual(microtime(true), $this->peek($relay, 'playbackEndsAt'));
    }

    public function test_cancel_with_no_active_response_logs_at_debug_only(): void
    {
        $relay = new BareWebsocketRelayV2();
        $this->poke($relay, 'room', 'test-room');
        \Illuminate\Support\Facades\Log::spy();

        $this->invoke($relay, 'handleOpenAIMessage', json_encode([
            'type' => 'error',
            'error' => ['type' => 'invalid_request_error', 'code' => 'response_cancel_not_active'],
        ]));
        $this->invoke($relay, 'handleOpenAIMessage', json_encode([
            'type' => 'error',
            'error' => ['type' => 'invalid_request_error', 'code' => 'something_else'],
        ]));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('log')->with('debug', '[OPENAI RELAY V2] OpenAI error', \Mockery::any())->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('log')->with('error', '[OPENAI RELAY V2] OpenAI error', \Mockery::any())->once();
    }

    private function poke(object $object, string $name, $value): void
    {
        $prop = new \ReflectionProperty($object, $name);
        $prop->setValue($object, $value);
    }

    private function peek(object $object, string $name)
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    private function invoke(object $object, string $method, ...$args)
    {
        return (new \ReflectionMethod($object, $method))->invoke($object, ...$args);
    }
}
