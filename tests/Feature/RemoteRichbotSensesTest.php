<?php

namespace Tests\Feature;

use App\Models\Command;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\RemoteRichbot;
use App\Models\User;
use App\Services\Executors\RemoteRichbotBuilderExecutor;
use App\Services\RemoteRichbotSenses;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class RemoteRichbotSensesTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private RemoteRichbot $device;

    private ?string $frame = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'senses-'.uniqid('', true).'@example.com']);
        $this->device = RemoteRichbot::query()->create([
            'remote_richbot_id' => 'test-'.Str::uuid(),
            'name' => 'Front desk',
            'status' => 'online',
            'user_id' => $this->owner->id,
            'last_seen' => now(),
        ]);
        $this->frame = RemoteRichbotSenses::framePath($this->device->remote_richbot_id);
        $this->app->instance(RemoteRichbotSenses::class, new class extends RemoteRichbotSenses {
            public array $asked = [];

            protected function askVision(string $jpeg, string $question): string
            {
                $this->asked[] = [$question, strlen($jpeg)];

                return 'Card says 555-0142';
            }
        });
    }

    protected function tearDown(): void
    {
        if ($this->frame && is_file($this->frame)) {
            unlink($this->frame);
        }
        parent::tearDown();
    }

    public function test_look_uses_a_fresh_frame_without_bothering_the_camera(): void
    {
        @mkdir(dirname($this->frame), 0755, true);
        file_put_contents($this->frame, str_repeat('J', 2000));

        $result = $this->executor()->remote_richbot_look(['remote_richbot_id' => $this->device->id, 'question' => 'What number is on the card?']);

        $this->assertTrue($result['success']);
        $this->assertSame('Card says 555-0142', $result['data']['answer']);
        $this->assertSame(0, Command::query()->where('remote_richbot_id', $this->device->id)->count());
    }

    public function test_look_turns_the_camera_on_and_off_when_there_is_no_frame(): void
    {
        $result = app(RemoteRichbotSenses::class)->look($this->device, $this->owner, 'What do you see?', 1);

        $this->assertFalse($result['success']);
        $this->assertSame(
            ['start_video', 'capture_image', 'stop_video'],
            Command::query()->where('remote_richbot_id', $this->device->id)->orderBy('id')->pluck('command')->all()
        );
    }

    public function test_offline_devices_are_not_asked(): void
    {
        $this->device->update(['last_seen' => now()->subHour()]);

        $result = app(RemoteRichbotSenses::class)->look($this->device, $this->owner, 'Anything?', 1);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('offline', $result['error']);
        $this->assertSame(0, Command::query()->where('remote_richbot_id', $this->device->id)->count());
    }

    public function test_listen_merges_voice_and_device_transcripts(): void
    {
        $conversation = Conversation::query()->create([
            'id' => (string) Str::uuid(),
            'title' => 'Room',
            'room' => 'remote-'.$this->device->remote_richbot_id,
        ]);
        $conversation->addMessage('user', 'Hello from the lobby');
        Event::query()->create(['remote_richbot_id' => $this->device->id, 'event_type' => 'transcript', 'details' => ['text' => 'Whisper heard this']]);

        $result = $this->executor()->remote_richbot_listen(['remote_richbot_id' => $this->device->id, 'minutes' => 5]);

        $this->assertEqualsCanonicalizing(['Hello from the lobby', 'Whisper heard this'], array_column($result['data']['heard'], 'text'));
    }

    public function test_say_queues_speech_and_strangers_cannot_reach_the_device(): void
    {
        $said = $this->executor()->remote_richbot_say(['remote_richbot_id' => 'Front desk', 'text' => 'Welcome in']);
        $this->assertTrue($said['success']);
        $this->assertSame(['text' => 'Welcome in'], Command::query()->find($said['data']['command_id'])->parameters);

        $stranger = User::factory()->create(['email' => 'senses-x-'.uniqid('', true).'@example.com']);
        $other = new RemoteRichbotBuilderExecutor($stranger);
        $this->assertFalse($other->remote_richbot_look(['remote_richbot_id' => $this->device->id])['success']);
        $this->assertFalse($other->remote_richbot_say(['remote_richbot_id' => $this->device->id, 'text' => 'hi'])['success']);
    }

    private function executor(): RemoteRichbotBuilderExecutor
    {
        return new RemoteRichbotBuilderExecutor($this->owner);
    }
}
