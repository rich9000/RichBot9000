<?php

use App\Models\Parameter;
use App\Models\Tool;
use App\Models\ToolGroup;
use App\Services\Executors\SurveyExecutor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $tool = Tool::query()->firstOrNew(['name' => 'survey_campaign_start']);
        $tool->fill([
            'description' => 'Start a campaign: publish the survey if it is still a draft, then email a unique take link to each pending contact. This write queues for approval like a one-shot send. Do not use survey_start for this — that begins taking a survey on a call.',
            'strict' => true,
            'source' => 'native',
            'executor_class' => SurveyExecutor::class,
            'executor_method' => 'survey_campaign_start',
            'requires_approval' => true,
        ]);
        $tool->save();

        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'campaign_id'],
            ['type' => 'integer', 'required' => true, 'description' => 'ID of the campaign to start']
        );
        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'send_email'],
            ['type' => 'boolean', 'required' => false, 'description' => 'If true (default), email the take link to each pending contact who has an email address']
        );

        $group = ToolGroup::query()->where('name', 'Survey Management')->first();
        if ($group && ! $group->tools()->where('tools.id', $tool->id)->exists()) {
            $group->tools()->attach($tool->id);
        }
    }

    public function down(): void
    {
        $tool = Tool::query()->where('name', 'survey_campaign_start')->first();
        if (! $tool) {
            return;
        }
        $tool->parameters()->delete();
        $tool->groups()->detach();
        $tool->assistants()->detach();
        $tool->delete();
    }
};
