<?php

namespace App\Console\Commands;

use App\Services\LiveStatusSweep;
use Illuminate\Console\Command;

class SweepLiveStatuses extends Command
{
    protected $signature = 'statuses:sweep';

    protected $description = 'End stale calls, idle old chats, and close meetings and campaigns past their dates.';

    public function handle(LiveStatusSweep $sweep): int
    {
        $counts = $sweep->run();
        $this->info(sprintf(
            'Ended %d calls, idled %d conversations, ended %d meetings, demoted %d draft campaigns, completed %d campaigns.',
            $counts['calls_ended'],
            $counts['conversations_idled'],
            $counts['meetings_ended'],
            $counts['campaigns_demoted'],
            $counts['campaigns_completed']
        ));

        return self::SUCCESS;
    }
}
