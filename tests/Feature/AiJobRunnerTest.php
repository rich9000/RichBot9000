<?php

namespace Tests\Feature;

use App\Models\AiJob;
use App\Models\AiJobStep;
use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Tool;
use App\Models\ToolApproval;
use App\Models\User;
use App\Services\AiJobService;
use App\Services\Tools\ToolDispatcher;
use App\Support\AiJobRunner;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AiJobRunnerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        AiJobRunner::$kicked = [];
    }

    public function test_an_async_run_is_marked_headless_and_kicked(): void
    {
        [$user, $assistant, $playbook] = $this->fixture();

        $started = app(AiJobService::class)->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Do it in the background',
            'assistant_id' => $assistant->id,
        ], null, ['kind' => 'cronbot', 'id' => 1]);

        $conversation = Conversation::query()->find($started['data']['conversation_id']);
        $this->assertTrue(AiJobRunner::isHeadless($conversation));
        $this->assertSame([$conversation->id], AiJobRunner::$kicked);
    }

    public function test_a_run_on_the_open_conversation_is_not_kicked(): void
    {
        [$user, $assistant, $playbook] = $this->fixture();
        $here = Conversation::query()->create([
            'title' => 'Open chat',
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'assistant_id' => $assistant->id,
        ]);

        $started = app(AiJobService::class)->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Do it here',
        ], $here);

        $this->assertTrue($started['success']);
        $this->assertFalse(AiJobRunner::isHeadless($here->fresh()));
        $this->assertSame([], AiJobRunner::$kicked);
    }

    public function test_an_approval_on_a_headless_job_kicks_the_next_step(): void
    {
        [$user, $assistant, $playbook, $tool] = $this->fixture(true);
        $assistant->tools()->attach($tool->id, ['requires_approval' => true]);

        $started = app(AiJobService::class)->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'Send then file',
            'assistant_id' => $assistant->id,
        ], null, ['kind' => 'queue', 'id' => 1]);
        $conversation = Conversation::query()->find($started['data']['conversation_id']);

        $queued = app(ToolDispatcher::class)->execute($tool->name, $user, [], $assistant, $conversation);
        $this->assertTrue((bool) ($queued['pending_approval'] ?? false));
        app(AiJobService::class)->notePendingApproval($conversation, (int) $queued['approval_id'], $queued);
        AiJobRunner::$kicked = [];

        app(AiJobService::class)->onApprovalResolved(ToolApproval::query()->find($queued['approval_id']), true, ['success' => true]);

        $job = AiJob::query()->find($started['data']['job_id']);
        $this->assertSame(AiJob::STATUS_RUNNING, $job->status);
        $this->assertSame('File it', $job->currentStep->label);
        $this->assertSame(AiJobStep::STATUS_RUNNING, $job->currentStep->status);
        $this->assertSame([$conversation->id], AiJobRunner::$kicked);
    }

    /**
     * @return array{0:User,1:Assistant,2:AiPlaybook,3:Tool}
     */
    private function fixture(bool $twoSteps = false): array
    {
        $user = User::factory()->create(['email' => 'runner-'.uniqid('', true).'@example.com']);
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Runner assistant',
            'system_message' => 'Do the step.',
        ]);
        $tool = Tool::query()->create([
            'name' => 'runner_send_'.uniqid(),
            'description' => 'Send something.',
            'source' => 'native',
            'requires_approval' => true,
        ]);
        $playbook = AiPlaybook::query()->create([
            'user_id' => $user->id,
            'name' => 'Runner '.uniqid(),
            'slug' => 'runner-'.uniqid(),
            'is_active' => true,
        ]);
        $steps = [['Send it', [$tool->name]]];
        if ($twoSteps) {
            $steps[] = ['File it', []];
        }
        foreach ($steps as $index => [$label, $tools]) {
            AiPlaybookStep::query()->create([
                'ai_playbook_id' => $playbook->id,
                'position' => $index,
                'kind' => 'do',
                'wave' => $index,
                'label' => $label,
                'brief' => 'Do this step.',
                'assistant_id' => $assistant->id,
                'suggested_tools' => $tools,
                'on_fail' => 'stop',
            ]);
        }

        return [$user, $assistant, $playbook, $tool];
    }
}
