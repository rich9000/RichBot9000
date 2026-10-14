<?php

namespace Tests\Feature;

use App\Models\Assistant;
use App\Models\Conversation;
use App\Models\ConversationPath;
use App\Models\Role;
use App\Models\Tool;
use App\Services\RemoteRichbotAccess;
use App\Services\Tools\ToolDispatcher;
use App\Models\Skill;
use App\Models\SkillGroup;
use App\Models\User;
use App\Services\AssistantChatService;
use App\Services\AssistantSkills;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantSkillsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_direct_and_group_skills_reach_the_prompt_and_tool(): void
    {
        $user = User::factory()->create(['email' => 'skills-'.uniqid('', true).'@example.com']);
        $assistant = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Skilled', 'system_message' => 'Base prompt.']);
        $plain = Assistant::query()->create(['user_id' => $user->id, 'name' => 'Plain', 'system_message' => 'Base prompt.']);
        $direct = $this->skill($user, 'Look through a RichBot', 'Use the camera');
        $grouped = $this->skill($user, 'Show it on a display', 'Main display first');
        $draft = $this->skill($user, 'Half done', 'Not ready', 'draft');
        $other = $this->skill($user, 'Someone else', 'Not attached');
        $assistant->skills()->attach([$direct->id, $draft->id]);
        $group = SkillGroup::query()->create(['user_id' => $user->id, 'name' => 'Display '.uniqid()]);
        $group->skills()->attach($grouped->id);
        $assistant->skillGroups()->attach($group->id);

        $skills = app(AssistantSkills::class);
        $this->assertEqualsCanonicalizing([$direct->id, $grouped->id], $skills->forAssistant($assistant)->pluck('id')->all());
        $index = $skills->indexText($assistant);
        $this->assertStringContainsString('Look through a RichBot (id '.$direct->id.'): Use the camera', $index);
        $this->assertStringNotContainsString('Half done', $index);

        $this->assertTrue($skills->open($assistant, $grouped->id)['success']);
        $this->assertSame('Body of Show it on a display', $skills->open($assistant, $grouped->id)['data']['body']);
        $this->assertFalse($skills->open($assistant, $other->id)['success']);
        $this->assertFalse($skills->open($plain, $direct->id)['success']);

        $this->assertSame('', $skills->indexText($plain));
        $this->assertNull($skills->chatTool($plain));
        $this->assertSame('open_skill', $skills->realtimeTool($assistant)['name']);

        $conversation = Conversation::query()->create(['id' => (string) Str::uuid(), 'title' => 'Chat', 'user_id' => $user->id, 'assistant_id' => $assistant->id]);
        $chat = app(AssistantChatService::class);
        $build = new \ReflectionMethod($chat, 'buildMessages');
        $system = $build->invoke($chat, $conversation, $assistant)[0]['content'];
        $this->assertStringContainsString('Base prompt.', $system);
        $this->assertStringContainsString('open_skill', $system);
        $toolsFor = new \ReflectionMethod($chat, 'toolsFor');
        $names = array_map(fn ($t) => $t['function']['name'], $toolsFor->invoke($chat, $assistant, $conversation));
        $this->assertContains('open_skill', $names);
        $plainNames = array_map(fn ($t) => $t['function']['name'], $toolsFor->invoke($chat, $plain, null));
        $this->assertNotContains('open_skill', $plainNames);

        $run = new \ReflectionMethod($chat, 'runToolCall');
        $out = json_decode($run->invoke($chat, ['id' => 'c1', 'function' => ['name' => 'open_skill', 'arguments' => json_encode(['skill_id' => $direct->id])]], $user, $assistant, $conversation), true);
        $this->assertSame('Body of Look through a RichBot', $out['data']['body']);
    }

    public function test_skill_tools_are_lent_while_attached_with_guardrails(): void
    {
        $admin = User::factory()->create(['email' => 'skills-admin-'.uniqid('', true).'@example.com']);
        $admin->roles()->attach(Role::query()->where('name', 'admin')->value('id'));
        $nobody = User::factory()->create(['email' => 'skills-nobody-'.uniqid('', true).'@example.com']);
        $tool = Tool::query()->create(['name' => 'skill_lent_'.uniqid(), 'description' => 'Lent by a skill.', 'source' => 'native', 'requires_approval' => true]);
        $assistant = Assistant::query()->create(['user_id' => $admin->id, 'name' => 'Borrower', 'system_message' => 'x', 'is_public' => true]);
        $skill = $this->skill($admin->fresh(), 'Uses a tool', 'Lends one');
        $skill->tools()->attach($tool->id);
        $assistant->skills()->attach($skill->id);
        $skills = app(AssistantSkills::class);

        $this->assertSame([$tool->id], $skills->lentTools($assistant)->pluck('id')->all());
        $this->assertFalse($assistant->tools()->where('tools.id', $tool->id)->exists());
        $conversation = Conversation::query()->create(['id' => (string) Str::uuid(), 'title' => 'Chat', 'user_id' => $admin->id, 'assistant_id' => $assistant->id]);
        $chat = app(AssistantChatService::class);
        $toolsFor = new \ReflectionMethod($chat, 'toolsFor');
        $names = array_map(fn ($t) => $t['function']['name'], $toolsFor->invoke($chat, $assistant, $conversation));
        $this->assertContains($tool->name, $names);
        $this->assertSame(count($names), count(array_unique($names)));

        // The dispatcher accepts it and keeps the tool's own approval setting.
        $queued = app(ToolDispatcher::class)->execute($tool->name, $admin, [], $assistant, $conversation);
        $this->assertTrue((bool) ($queued['pending_approval'] ?? false));

        // Anonymous visitors cannot start an assistant that borrows tools.
        $this->assertFalse(app(RemoteRichbotAccess::class)->mayStartAssistant(null, $assistant->id));

        // Detaching the skill takes the tool away.
        $assistant->skills()->detach($skill->id);
        $fresh = app(AssistantSkills::class);
        $this->assertTrue($fresh->lentTools($assistant)->isEmpty());
        try {
            app(ToolDispatcher::class)->execute($tool->name, $admin, [], $assistant, $conversation);
            $this->fail('Tool still usable after the skill was removed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not attached', $e->getMessage());
        }

        // A skill owner who may not attach the tool lends nothing.
        $theirs = $this->skill($nobody, 'Not allowed', 'Owner lacks the tool');
        $theirs->tools()->attach($tool->id);
        $assistant->skills()->attach($theirs->id);
        $this->assertTrue(app(AssistantSkills::class)->lentTools($assistant)->isEmpty());
    }

    public function test_public_phone_line_assistants_only_borrow_flagged_skills(): void
    {
        $admin = User::factory()->create(['email' => 'skills-line-'.uniqid('', true).'@example.com']);
        $admin->roles()->attach(Role::query()->where('name', 'admin')->value('id'));
        $tool = Tool::query()->create(['name' => 'skill_line_'.uniqid(), 'description' => 'x', 'source' => 'native']);
        $line = Assistant::query()->create(['user_id' => $admin->id, 'name' => 'On the line', 'system_message' => 'x']);
        ConversationPath::query()->create([
            'user_id' => $admin->id,
            'name' => 'Test line '.uniqid(),
            'nodes' => [
                ['id' => 'entry', 'type' => 'entry', 'subtype' => 'root', 'options' => ['twilioInbound' => ['enabled' => true, 'phoneNumber' => '+15550000000']]],
                ['id' => 'a', 'type' => 'action', 'subtype' => 'assistant', 'content' => ['assistantId' => $line->id]],
            ],
        ]);
        $skill = $this->skill($admin->fresh(), 'Line skill', 'Has a tool');
        $skill->tools()->attach($tool->id);
        $line->skills()->attach($skill->id);

        $this->assertTrue(app(AssistantSkills::class)->isPublicFacing($line));
        $this->assertTrue(app(AssistantSkills::class)->lentTools($line)->isEmpty());

        $skill->update(['lend_tools_to_public' => true]);
        $this->assertSame([$tool->id], app(AssistantSkills::class)->lentTools($line)->pluck('id')->all());
    }

    private function skill(User $user, string $name, string $summary, string $status = 'active'): Skill
    {
        return Skill::query()->create([
            'user_id' => $user->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'summary' => $summary,
            'body' => 'Body of '.$name,
            'status' => $status,
        ]);
    }
}
