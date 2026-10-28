<?php

namespace App\Support;

class BackgroundArtisan
{
    /**
     * Start an artisan command in the background.
     * Each argument is shell-quoted, so a room name cannot change the command.
     *
     * @param  list<string|int>  $arguments
     * @return array{pid: int, command: string}
     */
    public static function start(string $logBasename, array $arguments): array
    {
        $basePath = rtrim((string) (config('app.base_path') ?: base_path()), '/');
        $quoted = array_merge(
            [escapeshellarg((string) config('app.php_binary', '/usr/bin/php')), escapeshellarg($basePath.'/artisan')],
            array_map(fn ($argument) => escapeshellarg((string) $argument), $arguments)
        );
        $safeLog = preg_replace('/[^A-Za-z0-9._-]/', '_', $logBasename) ?: 'process';
        $log = escapeshellarg($basePath.'/storage/logs/'.$safeLog.'.log');
        $command = 'nohup '.implode(' ', $quoted).' >> '.$log.' 2>&1 & echo $!';
        $output = [];
        exec($command, $output);

        return [
            'pid' => (int) ($output[0] ?? 0),
            'command' => $command,
        ];
    }
}
