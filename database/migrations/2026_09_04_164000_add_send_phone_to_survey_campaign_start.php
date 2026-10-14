<?php

use App\Models\Parameter;
use App\Models\Tool;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $tool = Tool::query()->where('name', 'survey_campaign_start')->first();
        if (! $tool) {
            return;
        }

        $tool->description = 'Start a campaign: publish the survey if it is still a draft, then email take links and/or place outbound survey calls to pending contacts. This write queues for approval. send_email defaults true. Set send_phone true to call. Do not use survey_start for this.';
        $tool->save();

        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'send_phone'],
            ['type' => 'boolean', 'required' => false, 'description' => 'If true, place an outbound survey call to each pending contact who has a phone number']
        );
        Parameter::query()->updateOrCreate(
            ['tool_id' => $tool->id, 'name' => 'style'],
            ['type' => 'string', 'required' => false, 'description' => 'Call style: casual (default) or formal']
        );
    }

    public function down(): void
    {
        $tool = Tool::query()->where('name', 'survey_campaign_start')->first();
        if (! $tool) {
            return;
        }
        Parameter::query()->where('tool_id', $tool->id)->whereIn('name', ['send_phone', 'style'])->delete();
    }
};
