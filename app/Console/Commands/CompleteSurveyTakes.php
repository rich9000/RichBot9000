<?php

namespace App\Console\Commands;

use App\Models\SurveyResponse;
use App\Services\SurveyResponseCompletionService;
use Illuminate\Console\Command;

class CompleteSurveyTakes extends Command
{
    protected $signature = 'survey-takes:complete
                            {response? : Survey response id}
                            {--force : Run even if it already ran}';

    protected $description = 'Fire the after-each-take assistant when a person finishes a survey.';

    public function handle(SurveyResponseCompletionService $service): int
    {
        $id = $this->argument('response');
        if ($id) {
            $response = SurveyResponse::find($id);
            if (! $response) {
                $this->error('Response '.$id.' not found.');

                return self::FAILURE;
            }
            $conversation = $service->runIfReady($response, (bool) $this->option('force'));
            if ($conversation) {
                $this->info('Ran take conversation '.$conversation->id);
            } else {
                $this->info('Nothing to run for response '.$id.($response->take_error ? ': '.$response->take_error : '.'));
            }

            return self::SUCCESS;
        }

        $ran = $service->runDue();
        $this->info($ran ? "Ran {$ran} take completion(s)." : 'No take completions due.');

        return self::SUCCESS;
    }
}
