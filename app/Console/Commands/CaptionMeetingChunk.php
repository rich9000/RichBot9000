<?php

namespace App\Console\Commands;

use App\Models\MeetingRecordingChunk;
use App\Services\MeetingRecordingService;
use Illuminate\Console\Command;

class CaptionMeetingChunk extends Command
{
    protected $signature = 'meetings:caption-chunk {chunk}';

    protected $description = 'Transcribe one live meeting recording chunk into live_transcript.';

    public function handle(MeetingRecordingService $service): int
    {
        $chunk = MeetingRecordingChunk::find($this->argument('chunk'));
        if (! $chunk) {
            $this->error('Chunk not found.');

            return self::FAILURE;
        }
        $service->captionChunk($chunk);
        $this->info('Captioned chunk '.$chunk->id);

        return self::SUCCESS;
    }
}
