<?php

namespace Tests\Feature;

use App\Models\AiJob;
use App\Models\AiPlaybook;
use App\Models\AiPlaybookStep;
use App\Models\Assistant;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Skill;
use App\Models\Survey;
use App\Models\SurveyCampaign;
use App\Models\SurveyContact;
use App\Models\SurveyResponse;
use App\Models\User;
use App\Services\Executors\SkillBuilderExecutor;
use App\Services\SurveyResponseCompletionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PlaybookSkillAndSurveyTest extends TestCase
{
    use DatabaseTransactions;

    public function test_checkbox_flattens_the_playbook_into_a_skill_and_uncheck_hides_it(): void
    {
        $user = User::factory()->create(['email' => 'flat-'.uniqid('', true).'@example.com']);
        $playbook = AiPlaybook::query()->create([
            'user_id' => $user->id,
            'name' => 'File the demo',
            'slug' => 'file-the-demo-'.uniqid(),
            'description' => 'What to do after a demo request.',
            'is_active' => true,
        ]);
        AiPlaybookStep::query()->create([
            'ai_playbook_id' => $playbook->id,
            'position' => 0,
            'kind' => 'do',
            'wave' => 0,
            'label' => 'Save the contact',
            'brief' => 'Store the name and email.',
            'suggested_tools' => ['contact_add'],
            'on_fail' => 'stop',
        ]);

        $this->actingAs($user)->putJson('/api/admin/playbooks/'.$playbook->id, [
            'publish_as_skill' => true,
        ])->assertOk();

        $playbook->refresh();
        $skill = Skill::query()->findOrFail($playbook->skill_id);
        $this->assertSame('active', $skill->status);
        $this->assertStringContainsString('Save the contact', $skill->body);
        $this->assertStringContainsString('Store the name and email.', $skill->body);
        $this->assertStringContainsString('contact_add', $skill->body);

        $found = (new SkillBuilderExecutor($user))->skill_search(['query' => 'File the demo']);
        $this->assertTrue($found['success']);
        $this->assertCount(1, $found['data']);

        $this->actingAs($user)->putJson('/api/admin/playbooks/'.$playbook->id, [
            'publish_as_skill' => false,
        ])->assertOk();

        $this->assertSame('draft', $skill->fresh()->status);
        $hidden = (new SkillBuilderExecutor($user))->skill_search(['query' => 'File the demo']);
        $this->assertCount(0, $hidden['data']);
        $this->assertSame(0, AiJob::query()->where('ai_playbook_id', $playbook->id)->count());
    }

    public function test_finished_survey_starts_the_optional_playbook_without_a_model_turn(): void
    {
        $user = User::factory()->create(['email' => 'after-'.uniqid('', true).'@example.com']);
        $assistant = Assistant::query()->create([
            'user_id' => $user->id,
            'name' => 'Follow up',
            'system_message' => 'Follow the step.',
        ]);
        $playbook = AiPlaybook::query()->create([
            'user_id' => $user->id,
            'name' => 'After demo',
            'slug' => 'after-demo-'.uniqid(),
            'is_active' => true,
        ]);
        AiPlaybookStep::query()->create([
            'ai_playbook_id' => $playbook->id,
            'position' => 0,
            'kind' => 'do',
            'wave' => 0,
            'label' => 'Read the answers',
            'brief' => 'Use the survey facts.',
            'assistant_id' => $assistant->id,
            'on_fail' => 'stop',
        ]);
        $survey = Survey::query()->create([
            'created_by' => $user->id,
            'title' => 'Demo request',
            'status' => 'active',
            'take_assistant_id' => $assistant->id,
            'take_prompt' => 'File this demo request.',
            'take_playbook_id' => $playbook->id,
        ]);
        $campaign = SurveyCampaign::query()->create([
            'survey_id' => $survey->id,
            'created_by' => $user->id,
            'name' => 'Demo calls',
            'status' => 'active',
        ]);
        $contact = Contact::query()->create([
            'user_id' => $user->id,
            'email' => 'ada-'.uniqid().'@example.com',
        ]);
        $group = ContactGroup::query()->create([
            'contact_id' => $contact->id,
            'name' => 'Ada',
            'groupable_type' => User::class,
            'groupable_id' => $user->id,
        ]);
        $surveyContact = SurveyContact::query()->create([
            'survey_campaign_id' => $campaign->id,
            'contact_group_id' => $group->id,
            'status' => 'completed',
        ]);
        $response = SurveyResponse::query()->create([
            'survey_id' => $survey->id,
            'survey_campaign_id' => $campaign->id,
            'survey_contact_id' => $surveyContact->id,
            'completed_at' => now(),
        ]);

        $conversation = app(SurveyResponseCompletionService::class)->runIfReady($response);

        $this->assertNotNull($conversation);
        $job = AiJob::query()->where('ai_playbook_id', $playbook->id)->first();
        $this->assertNotNull($job);
        $this->assertSame($conversation->id, $job->conversation_id);
        $this->assertSame('survey_take', $job->fired_by['kind'] ?? null);
        $this->assertSame($response->id, $job->fired_by['id'] ?? null);
        $this->assertSame('File this demo request.', $job->goal);
        $this->assertSame('Demo request', $job->facts['survey']['title'] ?? null);
        $this->assertSame($conversation->id, $response->fresh()->take_conversation_id);
    }
}
