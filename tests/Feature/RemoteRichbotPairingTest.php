<?php

namespace Tests\Feature;

use App\Models\Command;
use App\Models\RemoteRichbot;
use App\Models\User;
use App\Services\OpenAIAssistant;
use App\Services\RemoteRichbotAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class RemoteRichbotPairingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function enroll(): array
    {
        return $this->postJson('/api/remote-richbots/enroll', [
            'name' => 'Test Pi',
            'platform' => 'linux',
            'version' => '0.1.0',
        ])->assertCreated()->json();
    }

    private function user(): User
    {
        return User::factory()->create(['email' => 'rr-pair-'.uniqid('', true).'@example.com']);
    }

    public function test_a_device_enrolls_without_an_account_and_waits_unclaimed(): void
    {
        $enrolled = $this->enroll();

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{3}-[A-Z2-9]{3}$/', $enrolled['pairing_code']);
        $this->assertGreaterThanOrEqual(32, strlen($enrolled['device_secret']));

        $device = RemoteRichbot::query()->where('remote_richbot_id', $enrolled['device_id'])->firstOrFail();
        $this->assertNull($device->user_id);
        $this->assertSame('unclaimed', $device->status);
        $this->assertNotSame($enrolled['device_secret'], $device->device_secret_hash);
        $this->assertArrayNotHasKey('device_secret_hash', $device->toArray());
        $this->assertArrayNotHasKey('pairing_code', $device->toArray());

        $access = app(RemoteRichbotAccess::class);
        $this->assertTrue($access->deviceFromSecret($enrolled['device_id'], $enrolled['device_secret'])?->is($device));
        $this->assertNull($access->deviceFromSecret($enrolled['device_id'], str_repeat('x', 48)));
        $this->assertNull($access->deviceFromSecret('someone-else', $enrolled['device_secret']));

        $config = $access->deviceConfig($device);
        $this->assertFalse($config['claimed']);
        $this->assertSame($enrolled['pairing_code'], $config['pairing_code']);
    }

    public function test_the_pairing_code_claims_the_device_and_queues_its_new_config(): void
    {
        $enrolled = $this->enroll();
        $owner = $this->user();
        Sanctum::actingAs($owner);

        $code = strtolower(str_replace('-', ' ', $enrolled['pairing_code']));
        $this->postJson('/api/remote-richbots/claim', ['pairing_code' => $code, 'name' => 'Kitchen RichBot'])
            ->assertOk()
            ->assertJsonPath('name', 'Kitchen RichBot')
            ->assertJsonPath('user_id', $owner->id);

        $device = RemoteRichbot::query()->where('remote_richbot_id', $enrolled['device_id'])->firstOrFail();
        $this->assertNull($device->pairing_code);
        $this->assertNotNull($device->claimed_at);

        $command = Command::query()->where('remote_richbot_id', $device->id)->firstOrFail();
        $this->assertSame('configure', $command->command);
        $this->assertSame('pending', $command->status);
        $parameters = is_array($command->parameters) ? $command->parameters : json_decode($command->parameters, true);
        $this->assertTrue($parameters['claimed']);
        $this->assertSame('Kitchen RichBot', $parameters['name']);

        // The code is spent.
        Sanctum::actingAs($this->user());
        $this->postJson('/api/remote-richbots/claim', ['pairing_code' => $enrolled['pairing_code']])->assertNotFound();
    }

    public function test_a_headless_device_cannot_be_taken_by_its_id_alone(): void
    {
        $enrolled = $this->enroll();
        $stranger = $this->user();
        Sanctum::actingAs($stranger);

        $this->postJson('/api/remote-richbots/register', ['remote_richbot_id' => $enrolled['device_id']])->assertForbidden();
        $device = RemoteRichbot::query()->where('remote_richbot_id', $enrolled['device_id'])->firstOrFail();
        $this->assertNull($device->user_id);
        $this->assertFalse(app(RemoteRichbotAccess::class)->canClaim($stranger, $device));
        $this->postJson('/api/remote-richbots/claim', ['pairing_code' => 'ZZZ-ZZZ'])->assertNotFound();
    }

    public function test_only_device_admins_claim_for_another_user(): void
    {
        $enrolled = $this->enroll();
        $other = $this->user();
        Sanctum::actingAs($this->user());

        $this->postJson('/api/remote-richbots/claim', ['pairing_code' => $enrolled['pairing_code'], 'user_id' => $other->id])
            ->assertForbidden();
        $this->assertNull(RemoteRichbot::query()->where('remote_richbot_id', $enrolled['device_id'])->value('user_id'));
    }

    public function test_device_speech_needs_the_secret_and_a_claimed_device(): void
    {
        $enrolled = $this->enroll();
        $headers = ['X-Richbot-Device' => $enrolled['device_id'], 'X-Richbot-Secret' => $enrolled['device_secret']];

        $this->postJson('/api/remote-richbots/device/speech', ['text' => 'hi'], $headers)->assertForbidden();
        $this->postJson('/api/remote-richbots/device/speech', ['text' => 'hi'], ['X-Richbot-Device' => $enrolled['device_id'], 'X-Richbot-Secret' => str_repeat('y', 48)])
            ->assertForbidden();

        RemoteRichbot::query()->where('remote_richbot_id', $enrolled['device_id'])->update(['user_id' => $this->user()->id]);
        $tts = Mockery::mock(OpenAIAssistant::class);
        $tts->shouldReceive('textToSpeech')->once()->with('hello there', 'alloy', 'tts-1')->andReturn('MP3DATA');
        $this->app->instance(OpenAIAssistant::class, $tts);

        $response = $this->post('/api/remote-richbots/device/speech', ['text' => 'hello there'], $headers);
        $response->assertOk();
        $this->assertSame('MP3DATA', $response->getContent());
        $this->assertStringStartsWith('audio/mpeg', $response->headers->get('Content-Type'));
    }

    public function test_stale_unclaimed_devices_are_dropped_on_the_next_enroll(): void
    {
        $stale = $this->enroll();
        RemoteRichbot::query()->where('remote_richbot_id', $stale['device_id'])->update([
            'created_at' => now()->subDays(8),
            'last_seen' => now()->subDays(2),
        ]);
        $waiting = $this->enroll();
        RemoteRichbot::query()->where('remote_richbot_id', $waiting['device_id'])->update([
            'created_at' => now()->subDays(8),
            'last_seen' => now(),
        ]);

        $this->enroll();

        $this->assertFalse(RemoteRichbot::query()->where('remote_richbot_id', $stale['device_id'])->exists());
        $this->assertTrue(RemoteRichbot::query()->where('remote_richbot_id', $waiting['device_id'])->exists());
    }
}
