<?php

namespace Tests\Unit;

use App\Exceptions\TokenBudgetExceeded;
use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\TokenBudget;
use App\Services\UsageContext;
use App\Services\UsageRecorder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class UsageAttributionTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        UsageContext::clear();
        parent::tearDown();
    }

    public function test_call_with_no_user_is_refused(): void
    {
        config(['token_budget.enabled' => true]);
        UsageContext::clear();

        try {
            TokenBudget::assertCanSpend(null);
            $this->fail('A billable call with no user should be refused.');
        } catch (TokenBudgetExceeded $e) {
            $this->assertStringContainsString('no user', $e->getMessage());
        }
    }

    public function test_recorder_keeps_assistant_and_cronbot_subject(): void
    {
        $user = User::factory()->create([
            'email' => 'usage-attr-'.uniqid('', true).'@example.com',
        ]);
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Desk '.uniqid(),
            'system_message' => 'Be brief.',
        ]);
        $conversation = Conversation::query()->create([
            'title' => 'Scheduled',
            'user_id' => $user->id,
            'assistant_id' => $assistant->id,
            'type' => 'cronbot',
            'status' => 'active',
            'path_state' => ['cronbot_id' => 42],
        ]);

        $event = UsageContext::using((int) $user->id, (string) $conversation->id, function () use ($assistant) {
            UsageContext::setAssistant((int) $assistant->id);

            return UsageRecorder::record([
                'kind' => 'chat',
                'model' => 'gpt-4o-mini',
                'total_tokens' => 25,
                'input_tokens' => 10,
                'output_tokens' => 15,
            ]);
        });

        $this->assertNotNull($event);
        $this->assertSame((int) $assistant->id, (int) $event->assistant_id);
        $this->assertSame('cronbot', $event->subject_type);
        $this->assertSame('42', $event->subject_id);
        $this->assertSame((int) $user->id, (int) $event->user_id);
    }

    public function test_admin_month_excludes_older_spend_and_groups_the_assistant(): void
    {
        $user = User::factory()->create([
            'email' => 'usage-month-'.uniqid('', true).'@example.com',
        ]);
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Month Desk '.uniqid(),
            'system_message' => 'Be brief.',
        ]);
        $old = UsageEvent::query()->create([
            'user_id' => $user->id,
            'assistant_id' => $assistant->id,
            'kind' => 'chat',
            'provider' => 'openai',
            'total_tokens' => 999,
        ]);
        $old->created_at = now()->subMonth()->startOfMonth();
        $old->save();
        UsageEvent::query()->create([
            'user_id' => $user->id,
            'assistant_id' => $assistant->id,
            'kind' => 'chat',
            'provider' => 'openai',
            'total_tokens' => 30,
        ]);

        $since = TokenBudget::currentPeriodStart();
        $month = UsageEvent::breakdown((int) $user->id, $since);
        $all = UsageEvent::breakdown((int) $user->id);
        $assistants = collect(UsageEvent::statsByAssistant($since))
            ->firstWhere('assistant_id', (int) $assistant->id);

        $this->assertSame(30, $month['tokens']);
        $this->assertSame(1029, $all['tokens']);
        $this->assertNotNull($assistants);
        $this->assertSame(30, $assistants['tokens']);
        $this->assertSame($assistant->name, $assistants['name']);
    }
}
