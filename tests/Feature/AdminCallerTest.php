<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\User;
use App\Services\AdminCaller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminCallerTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private User $owner;

    private Assistant $adminAssistant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['email' => 'line-'.uniqid('', true).'@example.com']);
        $this->admin = User::factory()->create([
            'email' => 'admin-'.uniqid('', true).'@example.com',
            'phone_number' => '7855550142',
        ]);
        $this->adminAssistant = Assistant::query()->create([
            'user_id' => $this->owner->id,
            'name' => 'Admin test assistant',
            'system_message' => 'Admin mode.',
        ]);
        config([
            'services.admin_caller.user_ids' => [$this->admin->id],
            'services.admin_caller.assistant_id' => $this->adminAssistant->id,
            'services.admin_caller.trust_attested' => true,
        ]);
    }

    public function test_an_attested_admin_number_switches_to_admin_mode(): void
    {
        $call = $this->inboundCall('+17855550142', AdminCaller::ATTESTED);

        $result = app(AdminCaller::class)->verify($call);

        $this->assertTrue($result['admin_mode']);
        $this->assertSame($this->adminAssistant->id, $result['data']['switch_assistant_id']);
        $this->assertSame($this->admin->id, $call->fresh()->path_state['admin_verified']['user_id']);
    }

    public function test_an_unattested_admin_number_asks_for_a_callback(): void
    {
        $call = $this->inboundCall('+17855550142', 'TN-Validation-Passed-B');

        $result = app(AdminCaller::class)->verify($call);

        $this->assertFalse($result['admin_mode']);
        $this->assertTrue($result['needs_callback']);
        $this->assertArrayNotHasKey('admin_verified', $call->fresh()->path_state);
    }

    public function test_a_stranger_or_an_outbound_call_never_switches(): void
    {
        $stranger = app(AdminCaller::class)->verify($this->inboundCall('+19135550100', AdminCaller::ATTESTED));
        $this->assertFalse($stranger['admin_mode']);
        $this->assertStringNotContainsString('785', $stranger['message']);

        $outbound = $this->inboundCall('+17855550142', AdminCaller::ATTESTED, 'outbound-api');
        $this->assertFalse(app(AdminCaller::class)->verify($outbound)['admin_mode']);
    }

    public function test_a_call_we_placed_to_the_admin_number_is_verified(): void
    {
        config(['services.admin_caller.trust_attested' => false]);
        $call = Conversation::query()->create([
            'id' => (string) Str::uuid(),
            'title' => 'App call',
            'user_id' => $this->owner->id,
            'type' => 'phone_call',
            'status' => 'active',
            'path_state' => ['twilio_call' => [
                'From' => '+17853699633',
                'To' => '+17855550142',
                'CallSid' => 'CA'.uniqid(),
                'Direction' => 'outbound-api',
            ]],
        ]);

        $result = app(AdminCaller::class)->verify($call);

        $this->assertTrue($result['admin_mode']);
        $this->assertSame('dialed_number_on_file', $call->fresh()->path_state['admin_verified']['method']);

        $state = $call->path_state;
        $state['twilio_call']['To'] = '+17855480022';
        $call->path_state = $state;
        $call->save();
        $other = app(AdminCaller::class)->verify($call->fresh());
        $this->assertFalse($other['admin_mode']);
        $this->assertTrue($other['needs_callback']);
    }

    public function test_trust_off_always_calls_back(): void
    {
        config(['services.admin_caller.trust_attested' => false]);
        $result = app(AdminCaller::class)->verify($this->inboundCall('+17855550142', AdminCaller::ATTESTED));

        $this->assertFalse($result['admin_mode']);
        $this->assertTrue($result['needs_callback']);
    }

    public function test_callback_goes_to_the_number_on_file_once_per_cooldown(): void
    {
        $call = $this->inboundCall('+19135550100', null);

        $first = app(AdminCaller::class)->requestCallback($call, 'check the pipeline');
        $this->assertTrue($first['success']);
        $callback = Conversation::query()->find($first['data']['callback_conversation_id']);
        $row = $callback->path_state['admin_callback'];
        $this->assertSame('+17855550142', $row['to_number']);
        $this->assertSame('+18665550199', $row['from_number']);
        $this->assertSame($this->owner->id, $callback->user_id);
        $this->assertSame($this->adminAssistant->id, $callback->assistant_id);
        $this->assertSame(40, strlen($row['token']));

        $second = app(AdminCaller::class)->requestCallback($call);
        $this->assertTrue($second['already_scheduled']);
    }

    public function test_answer_needs_the_token_and_works_once(): void
    {
        $call = $this->inboundCall('+17855550142', null);
        $id = app(AdminCaller::class)->requestCallback($call)['data']['callback_conversation_id'];
        $callback = Conversation::query()->find($id);
        $token = $callback->path_state['admin_callback']['token'];
        $state = $callback->path_state;
        $state['admin_callback']['call_sid'] = 'CA123';
        $callback->path_state = $state;
        $callback->save();

        $bad = $this->post('/api/admin-callback/'.$id.'/answer?token=wrong', ['CallSid' => 'CA123']);
        $bad->assertOk();
        $this->assertStringContainsString('expired', $bad->getContent());

        $wrongSid = $this->post('/api/admin-callback/'.$id.'/answer?token='.$token, ['CallSid' => 'CA999']);
        $this->assertStringContainsString('expired', $wrongSid->getContent());

        $good = $this->post('/api/admin-callback/'.$id.'/answer?token='.$token, ['CallSid' => 'CA123', 'From' => '+18665550199', 'To' => '+17855550142', 'Direction' => 'outbound-api']);
        $good->assertOk();
        $this->assertStringContainsString('<Stream url="wss://', $good->getContent());
        $this->assertStringContainsString('/twilio/'.$id.'/CA123', $good->getContent());
        $this->assertTrue($callback->fresh()->path_state['admin_callback']['answered']);

        $again = $this->post('/api/admin-callback/'.$id.'/answer?token='.$token, ['CallSid' => 'CA123']);
        $this->assertStringContainsString('expired', $again->getContent());
    }

    public function test_switching_modes_needs_a_verified_call_and_a_known_mode(): void
    {
        $builder = Assistant::query()->create([
            'user_id' => $this->owner->id,
            'name' => 'Builder test assistant',
            'system_message' => 'Builder mode.',
        ]);
        config(['services.admin_caller.modes' => ['lean' => $this->adminAssistant->id, 'builder' => $builder->id]]);
        $caller = app(AdminCaller::class);
        $call = $this->inboundCall('+19135550100', null);

        $refused = $caller->switchMode($call, 'builder');
        $this->assertFalse($refused['success']);
        $this->assertArrayNotHasKey('data', $refused);

        $state = $call->path_state;
        $state['admin_verified'] = ['user_id' => $this->admin->id, 'method' => 'callback'];
        $call->path_state = $state;
        $call->save();

        $switched = $caller->switchMode($call, 'Builder');
        $this->assertTrue($switched['data']['admin_mode']);
        $this->assertSame($builder->id, $switched['data']['switch_assistant_id']);
        $this->assertTrue($caller->isAdminAssistant($builder->id));
        $this->assertFalse($caller->isAdminAssistant(999999));

        $unknown = $caller->switchMode($call, 'root');
        $this->assertFalse($unknown['success']);
        $this->assertStringContainsString('lean, builder', $unknown['message']);
    }

    private function inboundCall(string $from, ?string $stir, string $direction = 'inbound'): Conversation
    {
        return Conversation::query()->create([
            'id' => (string) Str::uuid(),
            'title' => 'Inbound',
            'user_id' => $this->owner->id,
            'type' => 'phone_call',
            'status' => 'active',
            'path_state' => ['twilio_call' => array_filter([
                'From' => $from,
                'To' => '+18665550199',
                'CallSid' => 'CA'.uniqid(),
                'Direction' => $direction,
                'StirVerstat' => $stir,
            ])],
        ]);
    }
}
