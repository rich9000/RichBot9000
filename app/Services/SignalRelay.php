<?php

namespace App\Services;

use App\Models\Conversation;
use Illuminate\Support\Facades\Cache;

class SignalRelay
{
    public const OUTBOUND_PREFIX = 'signal-relay-out:';

    public function __construct(private SignalRoom $room) {}

    public function attach(Conversation $conversation): void
    {
        Conversation::query()
            ->where('signal_relay', true)
            ->where('id', '!=', $conversation->id)
            ->update(['signal_relay' => false]);
        $conversation->signal_relay = true;
        $conversation->save();
    }

    public function detach(Conversation $conversation): void
    {
        $conversation->signal_relay = false;
        $conversation->save();
    }

    /**
     * @param  array{message?: string, source?: string|null, timestamp?: mixed}  $row
     */
    public function appendInbound(array $row): void
    {
        if (app()->environment('testing') && ! config('signal.append_in_tests')) {
            return;
        }

        $text = trim((string) ($row['message'] ?? ''));
        if ($text === '') {
            return;
        }
        if (Cache::has(self::OUTBOUND_PREFIX.sha1($text))) {
            return;
        }

        $stamp = (string) ($row['timestamp'] ?? '');
        if (! Cache::add('signal-relay-in:'.sha1($stamp.'|'.$text), 1, now()->addHour())) {
            return;
        }

        $conversation = Conversation::query()->where('signal_relay', true)->first();
        if (! $conversation) {
            return;
        }

        $source = trim((string) ($row['source'] ?? ''));
        $content = $text;
        if ($source !== '' && ! str_starts_with($text, $source.':')) {
            $content = $source.': '.$text;
        }
        $conversation->addMessage('user', $content);
    }

    public function relayOutbound(Conversation $conversation, string $message, string $senderName): void
    {
        if (! $conversation->signal_relay) {
            return;
        }

        $this->room->send($message, $senderName);
    }

    public static function rememberOutbound(string $body): void
    {
        $body = trim($body);
        if ($body === '') {
            return;
        }
        Cache::put(self::OUTBOUND_PREFIX.sha1($body), 1, now()->addMinutes(30));
    }
}
