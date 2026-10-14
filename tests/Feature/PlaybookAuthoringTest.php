<?php

namespace Tests\Feature;

use App\Models\AiPlaybook;
use App\Models\Assistant;
use App\Models\Skill;
use App\Models\User;
use App\Services\PlaybookAuthoring;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PlaybookAuthoringTest extends TestCase
{
    use DatabaseTransactions;

    public function test_authoring_skills_and_the_maker_playbook_point_at_the_expert(): void
    {
        $user = User::factory()->create(['email' => 'author-'.uniqid('', true).'@example.com']);
        $general = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'General',
            'system_message' => 'General desk.',
        ]);

        $made = app(PlaybookAuthoring::class)->ensure($user, $general);
        app(PlaybookAuthoring::class)->ensure($user, $general);

        $this->assertSame(1, Skill::query()->where('user_id', $user->id)->where('name', 'Choose the assistant for a step')->count());
        $rule = Skill::query()->where('user_id', $user->id)->where('name', 'Choose the assistant for a step')->first();
        $this->assertStringContainsString('Do not leave it empty', $rule->body);
        $this->assertStringContainsString('do not invent an assistant', strtolower($rule->body));

        $expert = Assistant::query()->findOrFail($made['expert_id']);
        $this->assertSame(PlaybookAuthoring::EXPERT_NAME, $expert->name);
        $this->assertTrue($expert->skills()->where('name', 'Think through a goal')->exists());

        $maker = AiPlaybook::query()->with('steps')->findOrFail($made['playbook_ids'][0]);
        $this->assertNotNull($maker);
        $this->assertSame($user->id, $maker->user_id);
        $this->assertCount(4, $maker->steps);
        $this->assertSame('Think through the goal', $maker->steps[0]->label);
        $this->assertSame('gate', $maker->steps[2]->kind);
        $this->assertSame($expert->id, (int) $maker->steps[3]->assistant_id);
        $this->assertStringContainsString('grant_tools', Skill::query()->where('user_id', $user->id)->where('name', 'Write a playbook')->value('body'));
        $this->assertTrue($maker->enforce_tools);
        $this->assertTrue($maker->grant_tools);
        $this->assertSame($user->id, AiPlaybook::query()->findOrFail($made['playbook_ids'][1])->user_id);
        $this->assertSame($user->id, AiPlaybook::query()->findOrFail($made['playbook_ids'][2])->user_id);
        $booked = AiPlaybook::query()->with('steps')->findOrFail($made['playbook_ids'][3]);
        $this->assertStringStartsWith('book_the_appointment', $booked->slug);
        $this->assertTrue($booked->grant_tools);
        $this->assertSame('gate', $booked->steps[2]->kind);
        $this->assertSame($general->id, (int) $booked->steps[3]->assistant_id);
        $this->assertStringStartsWith('prepare_the_meeting', AiPlaybook::query()->findOrFail($made['playbook_ids'][6])->slug);
    }
}
