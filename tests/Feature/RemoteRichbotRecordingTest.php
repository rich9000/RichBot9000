<?php

namespace Tests\Feature;

use App\Models\Command;
use App\Models\RemoteRichbot;
use App\Models\RemoteRichbotRecording;
use App\Models\User;
use App\Services\RemoteRichbotAccess;
use App\Services\RemoteRichbotSenses;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RemoteRichbotRecordingTest extends TestCase
{
    use DatabaseTransactions;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('local');
    }

    private function device(User $owner, array $recording = ['enabled' => true]): RemoteRichbot
    {
        $this->secret = Str::random(48);

        return RemoteRichbot::create([
            'remote_richbot_id' => (string) Str::uuid(),
            'name' => 'Office',
            'user_id' => $owner->id,
            'status' => 'online',
            'device_secret_hash' => RemoteRichbotAccess::hashSecret($this->secret),
            'claimed_at' => now(),
            'settings' => ['recording' => $recording],
        ]);
    }

    private function user(): User
    {
        return User::factory()->create(['email' => 'rr-rec-'.uniqid('', true).'@example.com']);
    }

    private function upload(RemoteRichbot $device, array $body)
    {
        return $this->withHeaders([
            'X-Richbot-Device' => $device->remote_richbot_id,
            'X-Richbot-Secret' => $this->secret,
        ])->postJson('/api/remote-richbots/device/recordings', $body);
    }

    public function test_live_then_archive_posts_build_one_recording_with_audio(): void
    {
        $owner = $this->user();
        $device = $this->device($owner);
        $started = now()->subMinutes(2)->getTimestamp() + 0.25;

        $this->upload($device, ['segment_id' => 'seg_1', 'started_at' => $started, 'duration_ms' => 4200, 'live_text' => 'hey richbot what time is it'])
            ->assertCreated();
        $this->upload($device, [
            'segment_id' => 'seg_1', 'started_at' => $started, 'duration_ms' => 4200,
            'text' => 'Hey RichBot, what time is it?', 'text_model' => 'small.en-q5_1',
            'audio' => base64_encode('OggS fake opus'),
        ])->assertOk()->assertJsonPath('stored_audio', true);

        $row = RemoteRichbotRecording::query()->where('remote_richbot_id', $device->id)->sole();
        $this->assertSame('hey richbot what time is it', $row->live_text);
        $this->assertSame('Hey RichBot, what time is it?', $row->transcript());
        Storage::disk('local')->assertExists($row->audio_path);

        $heard = app(RemoteRichbotSenses::class)->listen($device, 5)['data']['heard'];
        $this->assertSame('Hey RichBot, what time is it?', end($heard)['text']);

        Sanctum::actingAs($owner);
        $list = $this->getJson("/api/remote-richbots/{$device->id}/recordings?tz=UTC&date=".now()->toDateString())
            ->assertOk()->json();
        $this->assertCount(1, $list['recordings']);
        $this->assertTrue($list['recordings'][0]['has_audio']);
        $this->assertArrayNotHasKey('audio_path', $list['recordings'][0]);
        $this->assertSame(1, $list['days'][now()->toDateString()]);

        $this->getJson("/api/remote-richbots/{$device->id}/recordings?q=what+time")->assertOk()->assertJsonCount(1, 'recordings');
        $this->get("/api/remote-richbots/{$device->id}/recordings/{$row->id}/audio")->assertOk()->assertHeader('Content-Type', 'audio/ogg');

        $this->deleteJson("/api/remote-richbots/{$device->id}/recordings/{$row->id}")->assertOk();
        Storage::disk('local')->assertMissing($row->audio_path);
    }

    public function test_devices_cannot_upload_while_recording_is_off_or_with_a_wrong_secret(): void
    {
        $device = $this->device($this->user(), ['enabled' => false]);
        $body = ['segment_id' => 'a', 'started_at' => time(), 'duration_ms' => 1000, 'live_text' => 'hello'];

        $this->upload($device, $body)->assertStatus(409);

        $device->update(['settings' => ['recording' => ['enabled' => true]]]);
        $this->withHeaders(['X-Richbot-Device' => $device->remote_richbot_id, 'X-Richbot-Secret' => str_repeat('x', 48)])
            ->postJson('/api/remote-richbots/device/recordings', $body)->assertForbidden();
        $this->assertSame(0, $device->recordings()->count());
    }

    public function test_audio_is_dropped_when_the_owner_keeps_audio_on_the_device(): void
    {
        $device = $this->device($this->user(), ['enabled' => true, 'upload_audio' => false]);
        $this->upload($device, ['segment_id' => 'b', 'started_at' => time(), 'duration_ms' => 1000, 'text' => 'hi', 'audio' => base64_encode('OggS x')])
            ->assertCreated()->assertJsonPath('stored_audio', false);
    }

    public function test_other_users_cannot_browse_or_play_recordings(): void
    {
        $device = $this->device($this->user());
        $this->upload($device, ['segment_id' => 'c', 'started_at' => time(), 'duration_ms' => 1000, 'text' => 'secret', 'audio' => base64_encode('OggS x')]);
        $row = RemoteRichbotRecording::query()->where('remote_richbot_id', $device->id)->sole();

        Sanctum::actingAs($this->user());
        $this->getJson("/api/remote-richbots/{$device->id}/recordings")->assertNotFound();
        $this->get("/api/remote-richbots/{$device->id}/recordings/{$row->id}/audio")->assertNotFound();
    }

    public function test_recording_settings_save_and_reach_the_device(): void
    {
        $owner = $this->user();
        $device = $this->device($owner, []);
        Sanctum::actingAs($owner);

        $this->patchJson("/api/remote-richbots/{$device->id}/settings", ['recording' => ['enabled' => true, 'retention_days' => 14]])
            ->assertOk();

        $settings = RemoteRichbotAccess::recordingSettings($device->fresh());
        $this->assertTrue($settings['enabled']);
        $this->assertSame(14, $settings['retention_days']);
        $this->assertTrue($settings['upload_audio']);

        $command = Command::query()->where('remote_richbot_id', $device->id)->sole();
        $this->assertSame('configure', $command->command);
        $this->assertTrue($command->parameters['settings']['recording']['enabled']);
    }

    public function test_prune_deletes_recordings_past_server_retention(): void
    {
        $device = $this->device($this->user(), ['enabled' => true, 'server_retention_days' => 7]);
        Storage::disk('local')->put('old.ogg', 'OggS');
        $device->recordings()->create(['segment_id' => 'old', 'started_at' => now()->subDays(8), 'duration_ms' => 1, 'audio_path' => 'old.ogg']);
        $device->recordings()->create(['segment_id' => 'new', 'started_at' => now()->subDays(6), 'duration_ms' => 1]);

        $this->artisan('remote-richbots:prune-recordings')->assertSuccessful();

        $this->assertSame(['new'], $device->recordings()->pluck('segment_id')->all());
        Storage::disk('local')->assertMissing('old.ogg');
    }
}
