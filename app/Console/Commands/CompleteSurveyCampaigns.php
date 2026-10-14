<?php

namespace App\Console\Commands;

use App\Models\SurveyCampaign;
use App\Services\SurveyCampaignCompletionService;
use Illuminate\Console\Command;

class CompleteSurveyCampaigns extends Command
{
    protected $signature = 'survey-campaigns:complete
                            {campaign? : Campaign id to run}
                            {--force : Run even if it already ran or contacts are still open}';

    protected $description = 'Fire a campaign completion assistant when a survey campaign is done.';

    public function handle(SurveyCampaignCompletionService $service): int
    {
        $id = $this->argument('campaign');
        if ($id) {
            $campaign = SurveyCampaign::find($id);
            if (! $campaign) {
                $this->error('Campaign '.$id.' not found.');

                return self::FAILURE;
            }
            $conversation = $service->runIfReady($campaign, (bool) $this->option('force'));
            if ($conversation) {
                $this->info('Ran completion conversation '.$conversation->id);
            } else {
                $this->info('Nothing to run for campaign '.$id.($campaign->completion_error ? ': '.$campaign->completion_error : '.'));
            }

            return self::SUCCESS;
        }

        $ran = $service->runDue();
        $this->info($ran ? "Ran {$ran} campaign completion(s)." : 'No campaign completions due.');

        return self::SUCCESS;
    }
}
