<?php

namespace App\Services;

use App\Models\Queue;
use App\Models\QueueItem;
use Illuminate\Support\Facades\Http;
use Throwable;

class QueueWebhookResponder
{
    public const SEVERITIES = ['none', 'low', 'medium', 'high'];

    /**
     * @return array<string, mixed>
     */
    public function present(QueueItem $item): array
    {
        $queued = in_array($item->status, ['pending', 'processing'], true);

        return [
            'ok' => true,
            'id' => $item->id,
            'external_id' => $this->publicExternalId($item),
            'status' => $item->status,
            'queued' => $queued,
            'result' => $this->resultFor($item),
            'error' => $item->status === 'failed' ? $item->error : null,
        ];
    }

    public function publicExternalId(QueueItem $item): string
    {
        $id = (string) $item->external_id;
        if (str_starts_with($id, 'wh-')) {
            return substr($id, 3);
        }

        return $id;
    }

    /**
     * @return array{allow:bool,categories:array<int,string>,severity:string,reason:string}|null
     */
    public function resultFor(QueueItem $item): ?array
    {
        if (is_array($item->verdict) && array_key_exists('allow', $item->verdict)) {
            return $this->normalizeVerdict($item->verdict);
        }

        return $this->parseFromText($item->result_text);
    }

    /**
     * @param  array<string, mixed>  $verdict
     * @return array{allow:bool,categories:array<int,string>,severity:string,reason:string}
     */
    public function applyVerdict(QueueItem $item, array $verdict): array
    {
        $normalized = $this->normalizeVerdict($verdict);
        $item->verdict = $normalized;
        $item->save();

        return $normalized;
    }

    public function deliver(QueueItem $item, ?Queue $queue = null): QueueItem
    {
        $item = $item->fresh() ?: $item;
        $queue = $queue ?: $item->queue;
        if (! is_array($item->verdict) || ! array_key_exists('allow', $item->verdict)) {
            $parsed = $this->parseFromText($item->result_text);
            if ($parsed) {
                $item->verdict = $parsed;
                $item->save();
            }
        }

        $url = $this->callbackUrl($item, $queue);
        if ($url === null) {
            return $item;
        }
        if ($item->callback_status === 'sent') {
            return $item;
        }

        $unsafe = $this->unsafeUrlReason($url);
        if ($unsafe) {
            $item->callback_status = 'failed';
            $item->callback_error = $unsafe;
            $item->save();

            return $item;
        }

        try {
            $http = Http::timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->acceptJson()
                ->asJson();
            $token = trim((string) ($queue?->getAttributes()['callback_token'] ?? $queue?->callback_token ?? ''));
            if ($token !== '') {
                $http = $http->withToken($token);
            }
            $response = $http->post($url, $this->present($item->fresh()));
            if ($response->successful()) {
                $item->callback_status = 'sent';
                $item->callback_error = null;
            } else {
                $item->callback_status = 'failed';
                $item->callback_error = 'HTTP '.$response->status();
            }
        } catch (Throwable $e) {
            $item->callback_status = 'failed';
            $item->callback_error = $e->getMessage();
        }
        $item->save();

        return $item->fresh();
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    public function resolveCallbackUrl(?Queue $queue, ?string $requestUrl, ?array $body = null): ?string
    {
        $fromRequest = trim((string) $requestUrl);
        if ($fromRequest === '' && is_array($body)) {
            $fromRequest = trim((string) ($body['callback_url'] ?? ''));
        }
        $fromQueue = trim((string) ($queue?->callback_url ?? ''));
        $source = $queue?->callbackSource() ?? Queue::CALLBACK_REQUEST;

        return match ($source) {
            Queue::CALLBACK_QUEUE => $fromQueue !== '' ? $fromQueue : null,
            Queue::CALLBACK_REQUEST_OR_QUEUE => $fromRequest !== '' ? $fromRequest : ($fromQueue !== '' ? $fromQueue : null),
            default => $fromRequest !== '' ? $fromRequest : null,
        };
    }

    public function callbackUrl(QueueItem $item, ?Queue $queue = null): ?string
    {
        $queue = $queue ?: $item->queue;
        $body = is_array($item->payload['body'] ?? null) ? $item->payload['body'] : [];

        return $this->resolveCallbackUrl($queue, null, $body);
    }

    public function unsafeUrlReason(string $url, bool $resolveHost = true): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return 'callback_url is not a valid URL.';
        }
        if (strtolower((string) $parts['scheme']) !== 'https') {
            return 'callback_url must be https.';
        }
        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'callback_url host is not allowed.';
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isBlockedIp($host) ? 'callback_url host is not allowed.' : null;
        }
        if (! $resolveHost) {
            return null;
        }
        $ips = $this->resolveHost($host);
        if (! $ips) {
            return null;
        }
        foreach ($ips as $ip) {
            if ($this->isBlockedIp($ip)) {
                return 'callback_url host is not allowed.';
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function resolveHost(string $host): array
    {
        $ips = [];
        foreach (@gethostbynamel($host) ?: [] as $ip) {
            $ips[] = $ip;
        }
        $records = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($records as $row) {
            if (! empty($row['ipv6'])) {
                $ips[] = $row['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }

    private function isBlockedIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * @param  array<string, mixed>  $verdict
     * @return array{allow:bool,categories:array<int,string>,severity:string,reason:string}
     */
    public function normalizeVerdict(array $verdict): array
    {
        $categories = $verdict['categories'] ?? [];
        if (is_string($categories)) {
            $categories = $categories === '' ? [] : [$categories];
        }
        if (! is_array($categories)) {
            $categories = [];
        }
        $categories = array_values(array_filter(array_map(function ($row) {
            return trim((string) $row);
        }, $categories)));

        $severity = strtolower(trim((string) ($verdict['severity'] ?? 'none')));
        if (! in_array($severity, self::SEVERITIES, true)) {
            $severity = 'none';
        }

        return [
            'allow' => filter_var($verdict['allow'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'categories' => $categories,
            'severity' => $severity,
            'reason' => trim((string) ($verdict['reason'] ?? '')),
        ];
    }

    /**
     * @return array{allow:bool,categories:array<int,string>,severity:string,reason:string}|null
     */
    public function parseFromText(?string $text): ?array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $decoded = json_decode($text, true);
        if (is_array($decoded) && array_key_exists('allow', $decoded)) {
            return $this->normalizeVerdict($decoded);
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
        if (! is_array($decoded) || ! array_key_exists('allow', $decoded)) {
            return null;
        }

        return $this->normalizeVerdict($decoded);
    }
};
