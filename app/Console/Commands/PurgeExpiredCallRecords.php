<?php

namespace App\Console\Commands;

use App\Services\CallRecordPurgeService;
use Illuminate\Console\Command;

class PurgeExpiredCallRecords extends Command
{
    protected $signature = 'calls:purge-retention';

    protected $description = 'Delete call and conversation records older than an assistant or path retention setting';

    public function handle(CallRecordPurgeService $purge): int
    {
        $ran = $purge->purgeExpired();
        $conversations = 0;
        foreach ($ran as $row) {
            $conversations += (int) ($row['counts']['conversations'] ?? 0);
        }
        $this->info('Retention purge checked '.count($ran).' targets and removed '.$conversations.' conversations.');

        return self::SUCCESS;
    }
}
