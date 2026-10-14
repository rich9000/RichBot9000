<?php

namespace App\Services;

use App\Models\Meeting;
use App\Models\MeetingMember;
use App\Models\MeetingRecording;
use App\Models\MeetingRecordingChunk;
use App\Services\TokenBudget;
use GuzzleHttp\Client;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class MeetingRecordingService
{
    public function startTake(Meeting $meeting, ?MeetingMember $member, ?int $userId, string $kind = 'attendee_audio'): MeetingRecording
    {
        if ($member) {
            $open = $meeting->recordings()
                ->where('meeting_member_id', $member->id)
                ->whereIn('status', ['recording', 'pending'])
                ->orderByDesc('id')
                ->first();
            if ($open) {
                return $open;
            }
        }

        return MeetingRecording::create([
            'meeting_id' => $meeting->id,
            'user_id' => $userId,
            'meeting_member_id' => $member?->id,
            'kind' => $kind,
            'status' => 'recording',
            'started_at' => now(),
        ]);
    }

    public function storeFile(MeetingRecording $recording, UploadedFile $file): MeetingRecording
    {
        $dir = 'meeting_recordings/'.$recording->meeting_id.'/'.$recording->id;
        $ext = strtolower((string) $file->getClientOriginalExtension()) ?: 'webm';
        $path = $file->storeAs($dir, 'take.'.$ext, 'local');
        $recording->file_path = $path;
        $recording->status = 'pending';
        $recording->save();

        return $recording;
    }

    public function storeChunk(MeetingRecording $recording, UploadedFile $file, int $seq, ?int $durationMs = null): MeetingRecordingChunk
    {
        $max = (int) config('meeting_takeaway.chunk_max_bytes', 2_000_000);
        if ($file->getSize() > $max) {
            throw new \RuntimeException('Chunk is too large.');
        }
        $exists = $recording->chunks()->where('seq', $seq)->first();
        if ($exists) {
            return $exists;
        }
        $dir = 'meeting_recordings/'.$recording->meeting_id.'/'.$recording->id.'/chunks';
        $path = $file->storeAs($dir, str_pad((string) $seq, 6, '0', STR_PAD_LEFT).'.webm', 'local');
        $chunk = MeetingRecordingChunk::create([
            'meeting_recording_id' => $recording->id,
            'seq' => $seq,
            'path' => $path,
            'duration_ms' => $durationMs,
            'byte_size' => $file->getSize(),
            'received_at' => now(),
        ]);
        $recording->status = 'recording';
        $recording->save();
        $this->queue('meetings:caption-chunk '.$chunk->id);

        return $chunk;
    }

    public function captionChunk(MeetingRecordingChunk $chunk): void
    {
        if ($chunk->captioned_at) {
            return;
        }
        $full = storage_path('app/'.$chunk->path);
        if (! is_file($full)) {
            return;
        }
        $recording = $chunk->recording()->with('meeting:id,user_id')->first();
        $text = $this->transcribeForRecording($recording, $full, 'gpt-4o-transcribe');
        if ($text === '') {
            return;
        }
        $recording = $chunk->recording;
        $live = trim((string) $recording->live_transcript);
        $recording->live_transcript = trim($live.' '.$text);
        $recording->save();
        $chunk->captioned_at = now();
        $chunk->save();
    }

    public function concat(MeetingRecording $recording): void
    {
        $chunks = $recording->chunks()->orderBy('seq')->get();
        if ($chunks->isEmpty()) {
            return;
        }
        $recording->status = 'transcoding';
        $recording->save();

        $dir = storage_path('app/meeting_recordings/'.$recording->meeting_id.'/'.$recording->id);
        @mkdir($dir, 0775, true);
        $listPath = $dir.'/concat.txt';
        $lines = [];
        foreach ($chunks as $chunk) {
            $full = storage_path('app/'.$chunk->path);
            if (! is_file($full)) {
                continue;
            }
            $wav = $dir.'/chunk-'.$chunk->seq.'.wav';
            $convert = new Process(['ffmpeg', '-y', '-i', $full, '-ar', '16000', '-ac', '1', $wav]);
            $convert->setTimeout(120);
            $convert->run();
            if ($convert->isSuccessful() && is_file($wav)) {
                $lines[] = "file '".str_replace("'", "'\\''", $wav)."'";
            }
        }
        if (! $lines) {
            $recording->status = 'failed';
            $recording->save();

            return;
        }
        file_put_contents($listPath, implode("\n", $lines)."\n");
        $out = $dir.'/take.wav';
        $process = new Process([
            'ffmpeg', '-y', '-f', 'concat', '-safe', '0', '-i', $listPath,
            '-ar', '16000', '-ac', '1', $out,
        ]);
        $process->setTimeout(300);
        $process->run();
        if (! $process->isSuccessful() || ! is_file($out)) {
            Log::warning('Meeting concat failed', ['recording' => $recording->id, 'error' => $process->getErrorOutput()]);
            $recording->status = 'failed';
            $recording->save();

            return;
        }
        $recording->file_path = 'meeting_recordings/'.$recording->meeting_id.'/'.$recording->id.'/take.wav';
        $recording->status = 'pending';
        $recording->save();
    }

    public function transcribe(MeetingRecording $recording): void
    {
        $path = $recording->file_path ? storage_path('app/'.$recording->file_path) : null;
        if (! $path || ! is_file($path)) {
            $this->concat($recording);
            $recording->refresh();
            $path = $recording->file_path ? storage_path('app/'.$recording->file_path) : null;
        }
        if (! $path || ! is_file($path)) {
            return;
        }
        $wav = $path;
        if (! str_ends_with(strtolower($path), '.wav') && ! str_ends_with(strtolower($path), '.mp3')) {
            $wav = preg_replace('/\.[^.]+$/', '.wav', $path) ?: $path.'.wav';
            $process = new Process(['ffmpeg', '-y', '-i', $path, '-ar', '16000', '-ac', '1', $wav]);
            $process->setTimeout(300);
            $process->run();
            if (! $process->isSuccessful()) {
                $recording->status = 'failed';
                $recording->save();

                return;
            }
        }
        $recording->status = 'transcribing';
        $recording->save();
        $text = $this->transcribeForRecording($recording, $wav, 'whisper-1');
        $recording->transcription = $text;
        $recording->status = $text === '' ? 'failed' : 'ready';
        $recording->save();
    }

    private function transcribeForRecording(?MeetingRecording $recording, string $path, string $model): string
    {
        $userId = $recording?->user_id ?: $recording?->meeting?->user_id;

        return UsageContext::using($userId ? (int) $userId : null, null, function () use ($path, $model) {
            return $this->transcribeFile($path, $model);
        });
    }

    public function transcribeFile(string $path, string $model = 'gpt-4o-transcribe'): string
    {
        $key = env('OPENAI_API_KEY');
        if (! $key || ! is_file($path)) {
            return '';
        }
        TokenBudget::assertCanSpend();
        try {
            $client = new Client(['timeout' => 120]);
            $response = $client->post('https://api.openai.com/v1/audio/transcriptions', [
                'headers' => ['Authorization' => 'Bearer '.$key],
                'multipart' => [
                    ['name' => 'file', 'contents' => fopen($path, 'r'), 'filename' => basename($path)],
                    ['name' => 'model', 'contents' => $model],
                ],
            ]);
            $body = json_decode((string) $response->getBody(), true);

            $text = trim((string) ($body['text'] ?? ''));
            if ($text !== '') {
                UsageRecorder::recordTranscription(
                    $model,
                    UsageRecorder::audioMsFromFile($path),
                    'MeetingRecordingService::transcribeFile'
                );
            }

            return $text;
        } catch (\Throwable $e) {
            Log::warning('Meeting transcribe failed', ['path' => $path, 'model' => $model, 'error' => $e->getMessage()]);
            if ($model === 'whisper-1') {
                return '';
            }
            try {
                $client = new Client(['timeout' => 120]);
                $response = $client->post('https://api.openai.com/v1/audio/transcriptions', [
                    'headers' => ['Authorization' => 'Bearer '.$key],
                    'multipart' => [
                        ['name' => 'file', 'contents' => fopen($path, 'r'), 'filename' => basename($path)],
                        ['name' => 'model', 'contents' => 'whisper-1'],
                    ],
                ]);
                $body = json_decode((string) $response->getBody(), true);
                $text = trim((string) ($body['text'] ?? ''));
                if ($text !== '') {
                    UsageRecorder::recordTranscription(
                        'whisper-1',
                        UsageRecorder::audioMsFromFile($path),
                        'MeetingRecordingService::transcribeFile'
                    );
                }

                return $text;
            } catch (\Throwable $e2) {
                Log::warning('Meeting whisper fallback failed', ['error' => $e2->getMessage()]);

                return '';
            }
        }
    }

    public function queue(string $artisanArgs): void
    {
        $cmd = escapeshellarg(PHP_BINARY)
            .' '.escapeshellarg(base_path('artisan'))
            .' '.$artisanArgs
            .' > /dev/null 2>&1 &';
        exec($cmd);
    }
}
