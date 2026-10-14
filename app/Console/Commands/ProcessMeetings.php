<?php

namespace App\Console\Commands;

use App\Models\Meeting;
use App\Services\MeetingCompletionService;
use Illuminate\Console\Command;

class ProcessMeetings extends Command
{
    protected $signature = 'meetings:process {meeting? : Meeting id} {--force : Re-run takeaway even if it already ran}';

    protected $description = 'Transcode recordings, run the Meeting Takeaway assistant, and email the report.';

    public function handle(MeetingCompletionService $service): int
    {
        $id = $this->argument('meeting');
        if ($id) {
            $meeting = Meeting::find($id);
            if (! $meeting) {
                $this->error('Meeting '.$id.' not found.');

                return self::FAILURE;
            }
            $service->process($meeting, (bool) $this->option('force'));
            $this->info('Processed meeting '.$id);

            return self::SUCCESS;
        }

        $ran = $service->runDue();
        $this->info($ran ? "Processed {$ran} meeting(s)." : 'No ended meetings waiting.');

        return self::SUCCESS;
    }
}
