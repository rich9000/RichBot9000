<?php

namespace App\Console\Commands;

use App\Services\TokenBudget;
use Illuminate\Console\Command;

class ResetTokenPeriods extends Command
{
    protected $signature = 'tokens:reset-period';

    protected $description = 'Expire unused monthly token allotments and start the current period.';

    public function handle(): int
    {
        $count = TokenBudget::resetDuePeriods();
        $this->info("Reset {$count} token period".($count === 1 ? '' : 's').'.');

        return self::SUCCESS;
    }
}
