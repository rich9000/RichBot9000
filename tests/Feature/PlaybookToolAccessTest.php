<?php

namespace Tests\Feature;

use App\Models\AiJob;
use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\Tool;
use App\Models\ToolGroup;
use App\Models\User;
use App\Services\AiJobService;
use App\Services\AssistantChatService;
use App\Services\PlaybookToolAccess;
use App\Services\Tools\ToolDispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PlaybookToolAccessTest extends TestCase
{
    use DatabaseTransactions;

    public function test_enforce_stops_a_step_when_the_assistant_lacks_the_tool(): void
    {
        [$user, $assistant, $tool] = $this->fixture();
        $playbook = $this->playbook($user, $assistant, $tool, true, false);

        $started = app(AiJobService::class)->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'File it',
            'assistant_id' => $assistant->id,
        ]);

        $this->assertTrue($started['success']);
        $job = AiJob::query()->find($started['data']['job_id']);
        $this->assertSame(AiJob::STATUS_WAITING_USER, $job->status);
        $this->assertSame([$tool->name], $job->currentStep->result['missing_tools'] ?? null);
        $this->assertFalse($assistant->fresh()->tools()->where('tools.id', $tool->id)->exists());
    }

    public function test_grant_lends_the_tool_to_the_job_only_and_drops_it_when_the_job_ends(): void
    {
        [$user, $assistant, $tool] = $this->fixture();
        $this->allow($user, $tool);
        $playbook = $this->playbook($user, $assistant, $tool, true, true);

        $started = app(AiJobService::class)->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'File it',
            'assistant_id' => $assistant->id,
        ]);

        $job = AiJob::query()->find($started['data']['job_id']);
        $this->assertSame(AiJob::STATUS_RUNNING, $job->status);
        $this->assertFalse($assistant->fresh()->tools()->where('tools.id', $tool->id)->exists());

        $access = app(PlaybookToolAccess::class);
        $jobConversation = Conversation::query()->find($job->conversation_id);
        $other = Conversation::query()->create([
            'title' => 'Someone else on the same assistant',
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'assistant_id' => $assistant->id,
        ]);
        $this->assertTrue($access->isScopedTool($jobConversation, $assistant, $tool));
        $this->assertFalse($access->isScopedTool($other, $assistant, $tool));

        $toolsFor = new \ReflectionMethod(AssistantChatService::class, 'toolsFor');
        $names = fn (Conversation $conversation) => array_map(
            fn (array $row) => $row['function']['name'] ?? null,
            $toolsFor->invoke(app(AssistantChatService::class), $assistant->fresh(), $conversation)
        );
        $this->assertContains($tool->name, $names($jobConversation));
        $this->assertNotContains($tool->name, $names($other));

        $queued = app(ToolDispatcher::class)->execute($tool->name, $user, [], $assistant, $jobConversation);
        $this->assertTrue((bool) ($queued['pending_approval'] ?? false));

        try {
            app(ToolDispatcher::class)->execute($tool->name, $user, [], $assistant, $other);
            $this->fail('A tool lent to one job ran on another conversation.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not attached', $e->getMessage());
        }

        app(AiJobService::class)->cancelJob($user, $job->id);

        $this->assertFalse($access->isScopedTool($jobConversation->fresh(), $assistant, $tool));
        $this->assertFalse($assistant->fresh()->tools()->where('tools.id', $tool->id)->exists());
    }

    public function test_release_still_detaches_a_grant_made_before_scoping(): void
    {
        [$user, $assistant, $tool] = $this->fixture();
        $assistant->tools()->attach($tool->id, ['requires_approval' => null]);
        $conversation = Conversation::query()->create([
            'title' => 'Old run',
            'user_id' => $user->id,
            'type' => 'chat',
            'status' => 'active',
            'assistant_id' => $assistant->id,
        ]);
        $job = AiJob::query()->create([
            'user_id' => $user->id,
            'conversation_id' => $conversation->id,
            'goal' => 'Old run',
            'status' => AiJob::STATUS_RUNNING,
            'result' => ['granted_tools' => [['assistant_id' => $assistant->id, 'tool_id' => $tool->id]]],
        ]);

        app(PlaybookToolAccess::class)->release($job);

        $this->assertFalse($assistant->fresh()->tools()->where('tools.id', $tool->id)->exists());
        $this->assertArrayNotHasKey('granted_tools', $job->fresh()->result ?? []);
    }

    public function test_grant_does_not_attach_a_tool_the_account_does_not_have(): void
    {
        [$user, $assistant, $tool] = $this->fixture();
        $playbook = $this->playbook($user, $assistant, $tool, true, true);

        $started = app(AiJobService::class)->runPlaybook($user, [
            'playbook' => $playbook->slug,
            'goal' => 'File it',
            'assistant_id' => $assistant->id,
        ]);

        $job = AiJob::query()->find($started['data']['job_id']);
        $this->assertSame(AiJob::STATUS_WAITING_USER, $job->status);
        $this->assertSame([$tool->name], $job->currentStep->result['missing_tools'] ?? null);
        $this->assertFalse($assistant->fresh()->tools()->where('tools.id', $tool->id)->exists());
    }

    /**
     * @return array{0:User,1:Assistant,2:Tool}
     */
    private function fixture(): array
    {
        $user = User::factory()->create(['email' => 'tools-'.uniqid('', true).'@example.com']);
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Tool check assistant',
            'system_message' => 'Do the step.',
        ]);
        $tool = Tool::query()->create([
            'name' => 'file_note_'.uniqid(),
            'description' => 'Save a note.',
            'source' => 'native',
            'requires_approval' => true,
        ]);

        return [$user, $assistant, $tool];
    }

    private function allow(User $user, Tool $tool): void
    {
        $group = ToolGroup::query()->create([
            'name' => 'Grant group '.uniqid(),
            'type' => ToolGroup::TYPE_PERSONAL,
            'user_id' => $user->id,
        ]);
        $group->tools()->attach($tool->id);
        $user->toolGroups()->attach($group->id);
    }

    private function playbook(User $user, Assistant $assistant, Tool $tool, bool $enforce, bool $grant): AiPlaybook
    {
        $playbook = AiPlaybook::query()->create([
            'user_id' => $user->id,
            'name' => 'Tool check '.uniqid(),
            'slug' => 'tool-check-'.uniqid(),
            'is_active' => true,
            'enforce_tools' => $enforce,
            'grant_tools' => $grant,
        ]);
        AiPlaybookStep::query()->create([
            'ai_playbook_id' => $playbook->id,
            'position' => 0,
            'kind' => 'do',
            'wave' => 0,
            'label' => 'Save the note',
            'brief' => 'Use the tool.',
            'assistant_id' => $assistant->id,
            'suggested_tools' => [$tool->name],
            'on_fail' => 'stop',
        ]);

        return $playbook;
    }
}
