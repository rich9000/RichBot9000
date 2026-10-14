<?php

namespace Tests\Feature;

use App\Models\AiJob;
use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Meeting;
use App\Models\Queue;
use App\Models\QueueItem;
use App\Models\User;
use App\Services\EmailQueueProcessor;
use App\Services\MeetingCompletionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class QueueAndMeetingPlaybookTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_queue_playbook_starts_a_job_and_skips_the_steps(): void
    {
        $user = User::factory()->create(['email' => 'qpb-'.uniqid('', true).'@example.com']);
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Queue playbook assistant',
            'system_message' => 'Follow the step.',
        ]);
        $playbook = AiPlaybook::query()->create([
            'user_id' => $user->id,
            'name' => 'File the mail',
            'slug' => 'file-the-mail-'.uniqid(),
            'is_active' => true,
        ]);
        AiPlaybookStep::query()->create([
            'ai_playbook_id' => $playbook->id,
            'position' => 0,
            'kind' => 'do',
            'wave' => 0,
            'label' => 'Read the message',
            'brief' => 'Use the queue item.',
            'assistant_id' => $assistant->id,
            'on_fail' => 'stop',
        ]);
        $queue = Queue::query()->create([
            'user_id' => $user->id,
            'name' => 'Inbox',
            'type' => Queue::TYPE_WEBHOOK,
            'webhook_token' => Queue::newWebhookToken(),
            'steps' => [[
                'handler' => 'assistant',
                'assistant_id' => $assistant->id,
                'prompt' => 'This step must not run.',
                'build_context' => true,
            ]],
            'playbook_id' => $playbook->id,
            'playbook_assistant_id' => $assistant->id,
            'is_active' => true,
        ]);
        QueueItem::query()->create([
            'queue_id' => $queue->id,
            'external_id' => 'mail-1',
            'from_address' => 'ada@example.com',
            'subject' => 'Demo request',
            'received_at' => now(),
            'status' => 'pending',
            'payload' => ['body' => 'Please call me.'],
            'step_results' => [],
        ]);

        $item = app(EmailQueueProcessor::class)->processNext($queue->fresh());

        $this->assertNotNull($item);
        $this->assertSame('processed', $item->status);
        $this->assertSame('playbook', $item->step_results[0]['handler'] ?? null);
        $job = AiJob::query()->where('ai_playbook_id', $playbook->id)->first();
        $this->assertNotNull($job);
        $this->assertSame('queue', $job->fired_by['kind'] ?? null);
        $this->assertSame($item->id, $job->fired_by['id'] ?? null);
        $this->assertStringContainsString('Demo request', (string) ($job->facts['item'] ?? ''));
        $this->assertSame($job->conversation_id, $item->conversation_id);
    }

    public function test_a_meeting_after_playbook_starts_a_job_instead_of_one_turn(): void
    {
        $user = User::factory()->create(['email' => 'mpb-'.uniqid('', true).'@example.com']);
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Meeting follow-up',
            'system_message' => 'Follow the step.',
        ]);
        $playbook = AiPlaybook::query()->create([
            'user_id' => $user->id,
            'name' => 'After the meeting',
            'slug' => 'after-the-meeting-'.uniqid(),
            'is_active' => true,
        ]);
        AiPlaybookStep::query()->create([
            'ai_playbook_id' => $playbook->id,
            'position' => 0,
            'kind' => 'do',
            'wave' => 0,
            'label' => 'File the actions',
            'brief' => 'Use the meeting facts.',
            'assistant_id' => $assistant->id,
            'on_fail' => 'stop',
        ]);
        $meeting = Meeting::query()->create([
            'user_id' => $user->id,
            'title' => 'Friday standup',
            'starts_at' => now(),
            'duration_minutes' => 30,
            'status' => 'ended',
            'presenter_user_id' => $user->id,
            'after_assistant_id' => $assistant->id,
            'after_prompt' => 'File the action items.',
            'after_playbook_id' => $playbook->id,
        ]);

        $conversation = app(MeetingCompletionService::class)->runAfterAssistant($meeting);

        $this->assertNotNull($conversation);
        $job = AiJob::query()->where('ai_playbook_id', $playbook->id)->first();
        $this->assertNotNull($job);
        $this->assertSame('meeting', $job->fired_by['kind'] ?? null);
        $this->assertSame($meeting->id, $job->fired_by['id'] ?? null);
        $this->assertSame('Friday standup', $job->facts['meeting']['title'] ?? null);
        $this->assertSame($conversation->id, $meeting->fresh()->after_conversation_id);
    }
}
