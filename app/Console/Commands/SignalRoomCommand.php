<?php

namespace App\Console\Commands;

use App\Services\SignalRoom;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class SignalRoomCommand extends Command
{
    protected $signature = 'signal:room';

    protected $description = 'Keep the RichBot9000Admin Signal receive loop running';

    public function handle(SignalRoom $room): int
    {
        $binary = (string) config('signal.binary');
        $dataDir = (string) config('signal.data_dir');
        $account = (string) config('signal.account');
        $socket = $room->socketPath();

        if ($binary === '' || ! is_executable($binary) || $dataDir === '' || $account === '') {
            $this->error('Signal account is not configured.');

            return self::FAILURE;
        }
        if (! $room->allows((string) config('signal.group_id'), (string) config('signal.group_name'))) {
            $this->error('Configured Signal room is not allowed.');

            return self::FAILURE;
        }

        if (! is_dir(dirname($socket))) {
            mkdir(dirname($socket), 0750, true);
        }
        if (file_exists($socket)) {
            @unlink($socket);
        }

        $process = new Process([
            $binary,
            '-o', 'json',
            '-d', $dataDir,
            '-a', $account,
            '--scrub-log',
            'daemon',
            '--socket', $socket,
            '--receive-mode', 'on-start',
            '--ignore-attachments',
            '--ignore-stories',
            '--ignore-avatars',
            '--ignore-stickers',
        ]);
        $process->setTimeout(null);
        $process->start();

        $readyAt = time() + 20;
        while (! file_exists($socket) && time() < $readyAt) {
            if (! $process->isRunning()) {
                $this->error(trim($process->getErrorOutput() ?: $process->getOutput()));

                return self::FAILURE;
            }
            usleep(200000);
        }
        if (! file_exists($socket)) {
            $process->stop(3);
            $this->error('Signal daemon did not open a socket.');

            return self::FAILURE;
        }

        $this->info('Signal receive loop is up.');

        while ($process->isRunning()) {
            $output = $process->getIncrementalOutput();
            if ($output !== '') {
                foreach (preg_split("/\r?\n/", $output) as $line) {
                    $decoded = json_decode(trim($line), true);
                    if (is_array($decoded)) {
                        $room->remember($decoded);
                    }
                }
            }
            $fp = @stream_socket_client('unix://'.$socket, $errno, $errstr, 5);
            if (! $fp) {
                sleep(2);
                continue;
            }
            stream_set_timeout($fp, 1);
            while ($process->isRunning()) {
                $output = $process->getIncrementalOutput();
                if ($output !== '') {
                    foreach (preg_split("/\r?\n/", $output) as $stdoutLine) {
                        $decoded = json_decode(trim($stdoutLine), true);
                        if (is_array($decoded)) {
                            $room->remember($decoded);
                        }
                    }
                }
                $line = fgets($fp);
                if ($line === false) {
                    $meta = stream_get_meta_data($fp);
                    if (! empty($meta['timed_out'])) {
                        continue;
                    }
                    break;
                }
                $decoded = json_decode($line, true);
                if (! is_array($decoded) || ($decoded['method'] ?? null) !== 'receive') {
                    continue;
                }
                $room->remember($decoded);
            }
            fclose($fp);
        }

        $detail = trim($process->getErrorOutput()."\n".$process->getOutput());
        file_put_contents(storage_path('logs/signal-room.log'), $detail."\n", FILE_APPEND | LOCK_EX);
        $this->error('Signal daemon stopped.');

        return self::FAILURE;
    }
}
