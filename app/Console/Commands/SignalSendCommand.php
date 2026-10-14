<?php

namespace App\Console\Commands;

use App\Services\SignalRoom;
use Illuminate\Console\Command;
use RuntimeException;

class SignalSendCommand extends Command
{
    protected $signature = 'signal:send {message : Text to send into RichBot9000Admin} {--name=Richbot : Name prefix}';

    protected $description = 'Send a message into the RichBot9000Admin Signal room';

    public function handle(SignalRoom $room): int
    {
        try {
            $room->send((string) $this->argument('message'), (string) $this->option('name'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sent to '.config('signal.group_name').'.');

        return self::SUCCESS;
    }
}
