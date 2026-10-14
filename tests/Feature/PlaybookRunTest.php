<?php

namespace Tests\Feature;

use App\Models\AiJob;
use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\ScheduledCronbot;
use App\Models\User;
use App\Services\AiJobService;
use App\Services\Executors\AiJobExecutor;
use App\Services\ConversationPathTextRunner;
use App\Services\PlaybookSkill;
use App\Services\PlaybookVoiceSession;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PlaybookRunTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        return User::factory()->create([
            'email' => 'playbook-'.uniqid('', true).'@example.com',
        ]);
    }

    private function assistant(User $user, string $name = 'Playbook assistant'): Assistant
    {
        return Assistant::query()->create([
            'user_id' => $user->id,
            'name' => $name,
            'system_message' => 'You follow the current step.',
        ]);
    }

    private function conversation(User $user, Assistant $assistant, array $extra = []): Conversation
    {
        return Conversation::query()->create(array_merge([
            'title' => 'Playbook call',
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'assistant_id' => $assistant->id,
        ], $extra));
    }

    private function playbook(User $user, array $steps): AiPlaybook
    {
        $playbook = AiPlaybook::query()->create([
            'name' => 'Test playbook '.uniqid(),
            'slug' => 'test-playbook-'.uniqid(),
            'is_active' => true,
            'user_id' => $user->id,
        ]);
        foreach ($steps as $index => $step) {
            AiPlaybookStep::query()->create([
                'ai_playbook_id' => $playbook->id,
                'position' => $index,
                'kind' => $step['kind'] ?? 'do',
                'wave' => 0,
                'label' => $step['label'],
                'brief' => $step['brief'],
                'assistant_id' => $step['assistant_id'] ?? null,
                'on_fail' => 'stop',
            ]);
        }

        return $playbook->fresh('steps');
    }

    private function jobs(): AiJobService
    {
        return app(AiJobService::class);
    }

    public function test_himself_stays_on_this_conversation_and_the_next_step_advances(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $here = $this->conversation($user, $assistant);
        $before = Conversation::query()->count();
        $playbook = $this->playbook($user, [
            ['label' => 'Ask', 'brief' => 'Ask the name'],
            ['label' => 'Wait', 'brief' => 'Wait for the company', 'kind' => 'gate'],
        ]);

        $started = $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Collect a demo request',
        ], $here, ['kind' => 'assistant', 'id' => $assistant->id]);

        $this->assertTrue($started['success']);
        $this->assertSame('self', $started['data']['mode']);
        $this->assertSame($here->id, $started['data']['conversation_id']);
        $this->assertStringContainsString('Ask the name', $started['data']['brief']);
        $this->assertSame($before, Conversation::query()->count());
        $this->assertSame($assistant->id, $here->fresh()->assistant_id);

        $done = $this->jobs()->completeStep($here->fresh(), $user, ['note' => 'Asked']);
        $this->assertTrue($done['success']);
        $this->assertSame($here->id, $here->fresh()->id);
        $status = $this->jobs()->statusForJob($user, $started['data']['job_id']);
        $this->assertSame('waiting_user', $status['data']['status']);
        $this->assertStringContainsString('Wait for the company', $this->jobs()->currentBrief($here->fresh()));
    }

    public function test_voice_session_update_includes_the_brief_and_does_not_switch_assistants(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $here = $this->conversation($user, $assistant, ['type' => 'call']);
        $playbook = $this->playbook($user, [
            ['label' => 'Ask', 'brief' => 'Ask the name'],
        ]);
        $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Collect a demo request',
        ], $here);

        $update = app(PlaybookVoiceSession::class)->sessionUpdate($here->fresh(), 'run_playbook');
        $this->assertSame('session.update', $update['type']);
        $this->assertStringContainsString('Ask the name', $update['session']['instructions']);
        $names = array_column($update['session']['tools'], 'name');
        foreach (['run_playbook', 'job_status', 'job_step_complete', 'job_cancel'] as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertSame($assistant->id, $here->fresh()->assistant_id);
    }

    public function test_async_run_uses_another_assistant_or_a_copy_and_status_works_by_id(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user, 'Caller');
        $other = $this->assistant($user, 'Other');
        $here = $this->conversation($user, $assistant);
        $playbook = $this->playbook($user, [
            ['label' => 'Ask', 'brief' => 'Ask the name', 'assistant_id' => $other->id],
        ]);

        $executor = new AiJobExecutor($user);
        $executor->setConversation($here);
        $otherRun = $executor->run_playbook([
            'playbook' => $playbook->slug,
            'goal' => 'Other assistant run',
            'assistant_id' => $other->id,
        ]);
        $this->assertTrue($otherRun['success']);
        $this->assertNotSame($here->id, $otherRun['data']['conversation_id']);
        $this->assertSame($assistant->id, $here->fresh()->assistant_id);
        $spawned = Conversation::query()->find($otherRun['data']['conversation_id']);
        $this->assertSame($other->id, $spawned->assistant_id);
        $status = $this->jobs()->statusForJob($user, $otherRun['data']['job_id']);
        $this->assertTrue($status['success']);
        $this->assertSame($otherRun['data']['job_id'], $status['data']['job_id']);
        $this->assertSame($playbook->id, $status['data']['playbook_id']);
        $this->assertSame('assistant', $otherRun['data']['fired_by']['kind'] ?? null);

        $copy = $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Copy run',
            'assistant_id' => $assistant->id,
        ], $here);
        $this->assertNotSame($here->id, $copy['data']['conversation_id']);
        $copyConversation = Conversation::query()->find($copy['data']['conversation_id']);
        $this->assertSame($assistant->id, $copyConversation->assistant_id);
        $copyStatus = $this->jobs()->statusForJob($user, $copy['data']['job_id']);
        $this->assertStringContainsString('Ask the name', $copyStatus['data']['steps'][0]['brief']);
    }

    public function test_two_starts_keep_separate_job_ids(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $playbook = $this->playbook($user, [
            ['label' => 'Ask', 'brief' => 'Ask the name'],
        ]);
        $first = $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'First image',
            'assistant_id' => $assistant->id,
            'facts' => ['item' => 'image-1'],
        ]);
        $second = $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Second image',
            'assistant_id' => $assistant->id,
            'facts' => ['item' => 'image-2'],
        ]);
        $this->assertNotSame($first['data']['job_id'], $second['data']['job_id']);
        $status = $this->jobs()->statusForJob($user, $first['data']['job_id']);
        $this->assertSame('First image', $status['data']['goal']);
    }

    public function test_cancel_closes_the_job_and_reading_the_skill_does_not(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $playbook = $this->playbook($user, [
            ['label' => 'Ask', 'brief' => 'Ask the name'],
        ]);
        $open = $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Stay open',
            'assistant_id' => $assistant->id,
        ]);
        $skill = app(PlaybookSkill::class)->ensure($user, $assistant);
        $this->assertStringContainsString('job_cancel', $skill->body);
        $this->assertStringContainsString('run_playbook', $skill->body);
        $this->assertTrue($this->jobs()->isMetaTool('run_playbook'));
        $still = $this->jobs()->statusForJob($user, $open['data']['job_id']);
        $this->assertNotSame('failed', $still['data']['status']);

        $doomed = $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Cancel me',
            'assistant_id' => $assistant->id,
        ]);
        $cancelled = $this->jobs()->cancelJob($user, $doomed['data']['job_id']);
        $this->assertTrue($cancelled['success']);
        $after = AiJob::query()->find($doomed['data']['job_id']);
        $this->assertFalse($after->isOpen());
    }

    public function test_a_send_on_a_call_waits_for_approval_without_a_confirm_button(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $here = $this->conversation($user, $assistant, ['type' => 'call']);
        $playbook = $this->playbook($user, [
            ['label' => 'Send', 'brief' => 'Send an email to a@b.com'],
            ['label' => 'Wait', 'brief' => 'Wait for the company', 'kind' => 'gate'],
        ]);
        $started = $this->jobs()->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Send the notes',
        ], $here);
        $this->assertSame('waiting_approval', $started['data']['status']);
        $state = $here->fresh()->path_state;
        $pending = is_array($state) ? ($state['easy_mode']['pending_delete']['token'] ?? '') : '';
        $this->assertSame('', $pending);
        $status = $this->jobs()->statusForJob($user, $started['data']['job_id']);
        $this->assertSame('waiting_approval', $status['data']['status']);
    }

    public function test_api_starts_async_rejects_a_missing_assistant_and_blocks_a_read_only_token(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $playbook = $this->playbook($user, [
            ['label' => 'Ask', 'brief' => 'Ask the name'],
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/playbooks/run', [
                'playbook' => $playbook->slug,
                'goal' => 'One image',
                'facts' => ['item' => 'image-9'],
            ])
            ->assertStatus(422);

        $started = $this->actingAs($user, 'sanctum')
            ->postJson('/api/playbooks/run', [
                'playbook' => $playbook->slug,
                'goal' => 'One image',
                'facts' => ['item' => 'image-9'],
                'assistant_id' => $assistant->id,
            ])
            ->assertCreated();
        $jobId = $started->json('job_id');
        $this->assertNotEmpty($jobId);
        $this->assertNotSame('done', $started->json('status'));
        $this->assertSame('api', $started->json('fired_by.kind'));

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/jobs/'.$jobId)
            ->assertOk()
            ->assertJsonPath('status', $started->json('status'))
            ->assertJsonPath('fired_by.kind', 'api');

        $readOnly = $user->createToken('read-only', ['api:read']);
        $this->withHeader('Authorization', 'Bearer '.$readOnly->plainTextToken)
            ->postJson('/api/playbooks/run', [
                'playbook' => $playbook->slug,
                'goal' => 'Blocked',
                'assistant_id' => $assistant->id,
            ])
            ->assertForbidden();
        $this->withHeader('Authorization', 'Bearer '.$readOnly->plainTextToken)
            ->postJson('/api/jobs/'.$jobId.'/cancel')
            ->assertForbidden();
    }

    public function test_playbook_cronbot_stores_the_job_and_other_types_still_run(): void
    {
        $user = $this->user();
        $assistant = $this->assistant($user);
        $playbook = $this->playbook($user, [
            ['label' => 'Ask', 'brief' => 'Ask the name'],
        ]);
        $cronbot = ScheduledCronbot::query()->create([
            'user_id' => $user->id,
            'assistant_id' => $assistant->id,
            'name' => 'Image loop',
            'type' => 'playbook',
            'prompt' => 'image-12',
            'is_repeating' => false,
            'is_active' => true,
            'status' => 'active',
            'next_run_at' => now()->subMinute(),
            'scheduling_metadata' => ['playbook' => $playbook->slug],
        ]);

        $this->artisan('cronbots:run', ['--run-id' => $cronbot->id])->assertSuccessful();
        $cronbot->refresh();
        $jobId = $cronbot->scheduling_metadata['last_result']['job_id'] ?? null;
        $this->assertNotEmpty($jobId);
        $job = AiJob::query()->find($jobId);
        $this->assertSame('image-12', $job->facts['item'] ?? null);
        $this->assertSame($assistant->id, Conversation::query()->find($job->conversation_id)->assistant_id);

        $returned = $this->conversation($user, $assistant);
        $mock = \Mockery::mock(ConversationPathTextRunner::class);
        $mock->shouldReceive('runAssistantCronbot')->once()->andReturn($returned);
        $mock->shouldReceive('runCronbot')->once()->andReturn($returned);
        $mock->shouldReceive('runToolCronbot')->once()->andReturn($returned);
        $this->app->instance(ConversationPathTextRunner::class, $mock);

        $assistantBot = ScheduledCronbot::query()->create([
            'user_id' => $user->id,
            'assistant_id' => $assistant->id,
            'name' => 'Assistant bot',
            'type' => 'assistant',
            'prompt' => 'Say hello',
            'is_repeating' => false,
            'is_active' => true,
            'status' => 'active',
            'next_run_at' => now()->subMinute(),
        ]);
        $pathBot = ScheduledCronbot::query()->create([
            'user_id' => $user->id,
            'name' => 'Path bot',
            'type' => 'conversation_path',
            'prompt' => 'Run the path',
            'is_repeating' => false,
            'is_active' => true,
            'status' => 'active',
            'next_run_at' => now()->subMinute(),
        ]);
        $toolBot = ScheduledCronbot::query()->create([
            'user_id' => $user->id,
            'name' => 'Tool bot',
            'type' => 'tool',
            'prompt' => 'Run the tool',
            'tools' => [['name' => 'skill_search', 'arguments' => []]],
            'is_repeating' => false,
            'is_active' => true,
            'status' => 'active',
            'next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('cronbots:run', ['--run-id' => $assistantBot->id])->assertSuccessful();
        $this->artisan('cronbots:run', ['--run-id' => $pathBot->id])->assertSuccessful();
        $this->artisan('cronbots:run', ['--run-id' => $toolBot->id])->assertSuccessful();
    }

    public function test_path_editor_has_no_playbook_node(): void
    {
        $src = file_get_contents(base_path('resources/js/spa/pathNodes.js'));
        $this->assertStringNotContainsString("subtype: 'playbook'", $src);
    }
}
