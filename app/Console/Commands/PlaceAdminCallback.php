<?php

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Services\AdminCaller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PlaceAdminCallback extends Command
{
    protected $signature = 'admin-callback:place {conversation : Callback conversation id} {--delay=0 : Seconds to wait so the first call can hang up}';

    protected $description = 'Call the admin back at the number on file with the admin assistant.';

    public function handle(AdminCaller $caller): int
    {
        $delay = max(0, min(120, (int) $this->option('delay')));
        if ($delay > 0) {
            sleep($delay);
        }

        $callback = Conversation::find($this->argument('conversation'));
        if (! $callback) {
            $this->error('Conversation not found.');

            return self::FAILURE;
        }

        try {
            $sid = $caller->placeCallback($callback);
        } catch (\Throwable $e) {
            Log::error('[admin-callback:place] Call failed', ['conversation_id' => $callback->id, 'error' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($sid ? 'Calling, SID '.$sid : 'Already placed or answered.');

        return self::SUCCESS;
    }
}
