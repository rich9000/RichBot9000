<?php

namespace App\Console\Commands;

use App\Models\RemoteRichbot;
use App\Models\RemoteRichbotRecording;
use App\Services\RemoteRichbotAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneRemoteRichbotRecordings extends Command
{
    protected $signature = 'remote-richbots:prune-recordings';

    protected $description = 'Delete headless RichBot recordings older than each device\'s server retention';

    public function handle(): int
    {
        $deviceIds = RemoteRichbotRecording::query()->distinct()->pluck('remote_richbot_id');
        $total = 0;
        foreach (RemoteRichbot::query()->whereIn('id', $deviceIds)->get() as $device) {
            $cutoff = now()->subDays(RemoteRichbotAccess::recordingSettings($device)['server_retention_days']);
            $device->recordings()->where('started_at', '<', $cutoff)->chunkById(500, function ($rows) use (&$total) {
                $paths = $rows->pluck('audio_path')->filter()->all();
                if ($paths) {
                    Storage::disk('local')->delete($paths);
                }
                RemoteRichbotRecording::query()->whereIn('id', $rows->pluck('id'))->delete();
                $total += $rows->count();
            });
        }
        $this->info("Deleted {$total} old recordings.");

        return self::SUCCESS;
    }
}
