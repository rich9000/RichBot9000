<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class MailPortalService
{
    public function configured(): bool
    {
        return (bool) ($this->baseUrl() && $this->token());
    }

    /**
     * Domains this app is allowed to manage. Status is fetched only for these.
     *
     * @return array<int, string>
     */
    public function managedDomainNames(): array
    {
        $raw = (string) config('services.mail_portal.domains', '');
        $names = array_values(array_filter(array_map(function ($name) {
            return strtolower(trim($name));
        }, preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [])));

        return array_values(array_unique($names));
    }

    public function allowsDomain(string $domain): bool
    {
        $managed = $this->managedDomainNames();
        if (! $managed) {
            return false;
        }

        return in_array(strtolower($this->domainName($domain)), $managed, true);
    }

    public function assertManagedDomain(string $domain): string
    {
        $domain = $this->domainName($domain);
        if ($domain === '' || ! $this->allowsDomain($domain)) {
            throw new RuntimeException('That domain is not in the managed domain list.');
        }

        return $domain;
    }

    public function assertManagedEmail(string $email): string
    {
        $email = strtolower(trim($email));
        if (! str_contains($email, '@')) {
            throw new RuntimeException('A full email address is required.');
        }
        [, $domain] = explode('@', $email, 2);
        $this->assertManagedDomain($domain);

        return $email;
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $this->assertConfigured();
        $managed = $this->managedDomainNames();
        $error = null;
        $remote = [];
        try {
            $remote = $this->remoteDomainsByName();
        } catch (\Throwable $e) {
            $error = self::redactSecrets($e->getMessage());
        }

        $domains = [];
        $addresses = [];
        foreach ($managed as $name) {
            $fromServer = $remote[$name] ?? null;
            if ($error && $fromServer === null) {
                $domains[] = [
                    'domain' => $name,
                    'description' => 'mail server unreachable',
                    'active' => false,
                    'visible_on_mail_server' => false,
                    'mailboxes' => 0,
                    'aliases' => 0,
                    'quota' => null,
                    'maxquota' => null,
                    'health_ok' => false,
                    'health_error' => $error,
                    'checks' => [],
                    'check_status' => [],
                    'addresses' => [],
                ];
                continue;
            }
            $row = $this->presentDomain($fromServer ?? ['domain' => $name], $name, $fromServer !== null);
            $domains[] = $row;
            foreach ($row['addresses'] ?? [] as $address) {
                $addresses[] = $address;
            }
        }

        return [
            'configured' => true,
            'reachable' => $error === null,
            'base_url' => $this->baseUrl(),
            'managed_domains' => $managed,
            'domains' => $domains,
            'addresses' => $addresses,
            'error' => $error,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listMailboxes(?string $domain = null): array
    {
        $this->assertConfigured();
        $domains = $domain ? [$this->assertManagedDomain($domain)] : $this->managedDomainNames();
        $rows = [];
        foreach ($domains as $name) {
            $payload = $this->request('GET', 'domains/'.$name.'/mailboxes');
            foreach ($this->unwrapList($payload) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $presented = $this->presentMailbox($row, $name);
                if ($this->allowsDomain($presented['domain'] ?? $name)) {
                    $rows[] = $presented;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createMailbox(array $input): array
    {
        $this->assertConfigured();
        $domain = $this->assertManagedDomain((string) ($input['domain'] ?? ''));
        $localPart = strtolower(trim((string) ($input['local_part'] ?? '')));
        if ($localPart === '' || str_contains($localPart, '@')) {
            throw new RuntimeException('local_part is the mailbox name before @, without the domain.');
        }
        $password = trim((string) ($input['password'] ?? ''));
        $generated = false;
        if ($password === '') {
            $password = Str::password(20, true, true, false);
            $generated = true;
        }
        $name = trim((string) ($input['name'] ?? ''));
        $payload = [
            'local_part' => $localPart,
            'password' => $password,
        ];
        if ($name !== '') {
            $payload['name'] = $name;
        }

        $result = $this->request('POST', 'domains/'.$domain.'/mailboxes', [], $payload);
        $mailbox = $this->presentMailbox(
            is_array($result['data'] ?? null) ? $result['data'] : array_merge($payload, [
                'username' => $localPart.'@'.$domain,
                'domain' => $domain,
            ]),
            $domain
        );

        return [
            'mailbox' => $mailbox,
            'email' => $mailbox['email'] ?? ($localPart.'@'.$domain),
            'password' => $password,
            'password_generated' => $generated,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateMailbox(array $input): array
    {
        $this->assertConfigured();
        $email = $this->assertManagedEmail((string) ($input['email'] ?? ''));
        $body = [];
        if (array_key_exists('password', $input) && trim((string) $input['password']) !== '') {
            $body['password'] = (string) $input['password'];
        }
        if (array_key_exists('name', $input) && $input['name'] !== null && $input['name'] !== '') {
            $body['name'] = (string) $input['name'];
        }
        if (! $body) {
            throw new RuntimeException('Provide a new password or name.');
        }
        $result = $this->request('PATCH', 'mailboxes/'.rawurlencode($email), [], $body);
        $row = is_array($result['data'] ?? null) ? $result['data'] : ['username' => $email];
        $presented = $this->presentMailbox($row, $this->domainFromEmail($email));
        $out = ['mailbox' => $presented, 'email' => $email];
        if (isset($body['password'])) {
            $out['password'] = $body['password'];
        }

        return $out;
    }

    public function resetMailboxPassword(string $email, ?string $password = null): array
    {
        $password = trim((string) $password);
        $generated = false;
        if ($password === '') {
            $password = Str::password(20, true, true, false);
            $generated = true;
        }
        $result = $this->updateMailbox([
            'email' => $email,
            'password' => $password,
        ]);
        $result['password'] = $password;
        $result['password_generated'] = $generated;

        return $result;
    }

    public function deleteMailbox(string $email): array
    {
        $this->assertConfigured();
        $email = $this->assertManagedEmail($email);
        $this->request('DELETE', 'mailboxes/'.rawurlencode($email));
        try {
            $this->request('DELETE', 'aliases/'.rawurlencode($email));
        } catch (RuntimeException $e) {
            // Mailbox delete may already remove the matching alias.
        }

        return ['email' => $email, 'deleted' => true];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listMessages(string $email, string $password, ?int $limit = null): array
    {
        $this->assertConfigured();
        $email = $this->assertManagedEmail($email);
        $password = (string) $password;
        if ($password === '') {
            throw new RuntimeException('Mailbox password is required to read mail.');
        }
        $query = ['password' => $password];
        if ($limit) {
            $query['limit'] = $limit;
        }
        $payload = $this->request('GET', 'mailboxes/'.rawurlencode($email).'/messages', $query);
        $rows = [];
        foreach ($this->unwrapList($payload) as $row) {
            if (is_array($row)) {
                $rows[] = $this->presentMessage($row);
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMessage(string $email, string $password, string $id): array
    {
        $this->assertConfigured();
        $email = $this->assertManagedEmail($email);
        if ($password === '' || $id === '') {
            throw new RuntimeException('Mailbox password and message id are required.');
        }
        $payload = $this->request(
            'GET',
            'mailboxes/'.rawurlencode($email).'/messages/'.rawurlencode($id),
            ['password' => $password]
        );
        $row = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        return $this->presentMessage(is_array($row) ? $row : ['raw' => $row]);
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('Mail portal is not configured. Set MAIL_PORTAL_API_URL and MAIL_PORTAL_TOKEN.');
        }
        if (! $this->managedDomainNames()) {
            throw new RuntimeException('No managed domains configured. Set MAIL_PORTAL_DOMAINS.');
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function remoteDomainsByName(): array
    {
        $payload = $this->request('GET', 'domains');
        $out = [];
        foreach ($this->unwrapList($payload) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = strtolower((string) ($row['domain'] ?? $row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $out[$name] = $row;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $remote
     * @return array<string, mixed>
     */
    private function presentDomain(array $remote, string $name, bool $visibleOnServer): array
    {
        $health = null;
        $healthError = null;
        $addresses = [];
        try {
            $health = $this->request('GET', 'domains/'.$name.'/health');
        } catch (RuntimeException $e) {
            $healthError = $e->getMessage();
        }
        try {
            $payload = $this->request('GET', 'domains/'.$name.'/addresses');
            foreach ($this->unwrapList($payload) as $row) {
                if (is_array($row)) {
                    $addresses[] = $this->presentAddress($row, $name);
                }
            }
        } catch (RuntimeException $e) {
            $healthError = $healthError ?: $e->getMessage();
        }

        $checks = is_array($health['checks'] ?? null) ? $health['checks'] : [];
        $checkMap = [];
        $allOk = $health !== null;
        foreach ($checks as $check) {
            if (! is_array($check)) {
                continue;
            }
            $key = (string) ($check['key'] ?? '');
            $status = strtolower((string) ($check['status'] ?? ''));
            if ($key !== '') {
                $checkMap[$key] = $status;
            }
            if ($status !== 'ok') {
                $allOk = false;
            }
        }

        return [
            'domain' => $name,
            'description' => $remote['description'] ?? '',
            'active' => (bool) ($remote['active'] ?? false),
            'visible_on_mail_server' => $visibleOnServer,
            'mailboxes' => (int) ($remote['mailboxes'] ?? count(array_filter($addresses, fn ($row) => ($row['type'] ?? '') === 'mailbox'))),
            'aliases' => (int) ($remote['aliases'] ?? count(array_filter($addresses, fn ($row) => in_array($row['type'] ?? '', ['alias', 'forward', 'catch_all'], true)))),
            'quota' => $remote['quota'] ?? null,
            'maxquota' => $remote['maxquota'] ?? null,
            'health_ok' => $allOk && $healthError === null,
            'health_error' => $healthError,
            'checks' => $checks,
            'check_status' => $checkMap,
            'addresses' => $addresses,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentMailbox(array $row, string $domain): array
    {
        $email = strtolower((string) ($row['username'] ?? $row['email'] ?? $row['address'] ?? ''));
        $local = (string) ($row['local_part'] ?? '');
        if ($email === '' && $local !== '') {
            $email = strtolower($local.'@'.$domain);
        }
        if ($local === '' && str_contains($email, '@')) {
            $local = explode('@', $email, 2)[0];
        }

        return [
            'email' => $email,
            'local_part' => $local,
            'domain' => strtolower((string) ($row['domain'] ?? $this->domainFromEmail($email) ?: $domain)),
            'name' => $row['name'] ?? '',
            'active' => array_key_exists('active', $row) ? (bool) $row['active'] : true,
            'forward_only' => (bool) ($row['forward_only'] ?? false),
            'quota' => $row['quota'] ?? null,
            'created' => $row['created'] ?? $row['created_at'] ?? null,
            'modified' => $row['modified'] ?? $row['modified_at'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentAddress(array $row, string $domain): array
    {
        $address = strtolower((string) ($row['address'] ?? $row['username'] ?? $row['email'] ?? ''));
        $type = (string) ($row['type'] ?? '');
        if ($type === '' && ($row['forward_only'] ?? false)) {
            $type = 'alias';
        }
        if ($type === '') {
            $type = 'mailbox';
        }

        return [
            'address' => $address,
            'domain' => $this->domainFromEmail($address) ?: $domain,
            'type' => $type,
            'name' => $row['name'] ?? '',
            'active' => array_key_exists('active', $row) ? (bool) $row['active'] : true,
            'forward_only' => (bool) ($row['forward_only'] ?? ($type !== 'mailbox')),
            'goto' => $row['goto'] ?? ($type === 'mailbox' ? $address : ''),
            'created' => $row['created'] ?? $row['created_at'] ?? null,
            'modified' => $row['modified'] ?? $row['modified_at'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentMessage(array $row): array
    {
        $id = $row['id'] ?? $row['uid'] ?? $row['message_id'] ?? $row['seq'] ?? null;
        $from = $row['from'] ?? $row['from_address'] ?? $row['sender'] ?? null;
        if (is_array($from)) {
            $from = $from['email'] ?? $from['address'] ?? json_encode($from);
        }

        return [
            'id' => $id,
            'uid' => $row['uid'] ?? $id,
            'from' => $from,
            'to' => $row['to'] ?? $row['to_address'] ?? null,
            'subject' => $row['subject'] ?? '',
            'date' => $row['date'] ?? $row['internal_date'] ?? $row['sent_at'] ?? null,
            'seen' => $row['seen'] ?? $row['is_seen'] ?? null,
            'snippet' => $row['snippet'] ?? $row['preview'] ?? $row['text'] ?? $row['body'] ?? null,
            'body' => $row['body'] ?? $row['text'] ?? $row['html'] ?? null,
            'raw' => $row,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $url = rtrim($this->baseUrl(), '/').'/'.ltrim($path, '/');
        $http = Http::timeout(45)
            ->acceptJson()
            ->withToken($this->token())
            ->withHeaders(['Accept' => 'application/json']);
        if (! config('services.mail_portal.verify', true)) {
            $http = $http->withOptions(['verify' => false]);
        }

        $method = strtoupper($method);
        try {
            $response = match ($method) {
                'GET' => $http->get($url, $query),
                'POST' => $http->asJson()->post($url, $body ?? []),
                'PATCH' => $http->asJson()->patch($url, $body ?? []),
                'PUT' => $http->asJson()->put($url, $body ?? []),
                'DELETE' => $query
                    ? $http->withQueryParameters($query)->delete($url)
                    : $http->delete($url),
                default => throw new RuntimeException('Unsupported mail portal method.'),
            };

            return $this->decode($response);
        } catch (RuntimeException $e) {
            throw new RuntimeException(self::redactSecrets($e->getMessage()), (int) $e->getCode(), $e);
        } catch (\Throwable $e) {
            throw new RuntimeException(self::redactSecrets($e->getMessage()), 0, $e);
        }
    }

    public static function redactSecrets(string $message): string
    {
        $message = preg_replace('/password=[^&\s"\']+/i', 'password=[redacted]', $message) ?? $message;
        $message = preg_replace('/("password"\s*:\s*")[^"]*(")/i', '$1[redacted]$2', $message) ?? $message;

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $json = $response->json();
        $data = is_array($json) ? $json : [];
        if ($response->successful()) {
            return $data;
        }

        $message = $data['message'] ?? $data['error'] ?? $response->body();
        if (isset($data['errors']) && is_array($data['errors'])) {
            $flat = [];
            array_walk_recursive($data['errors'], function ($value) use (&$flat) {
                if (is_string($value)) {
                    $flat[] = $value;
                }
            });
            if ($flat) {
                $message = implode(' ', $flat);
            }
        }
        $status = $response->status();
        throw new RuntimeException(trim((string) $message) !== ''
            ? (string) $message
            : 'Mail portal request failed (HTTP '.$status.').');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, mixed>
     */
    private function unwrapList(array $payload): array
    {
        if (array_is_list($payload)) {
            return $payload;
        }
        foreach (['data', 'mailboxes', 'addresses', 'messages', 'domains', 'items'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return array_is_list($payload[$key]) ? $payload[$key] : [$payload[$key]];
            }
        }

        return [];
    }

    private function domainName(string $value): string
    {
        $value = strtolower(trim($value));
        if (str_contains($value, '@')) {
            return $this->domainFromEmail($value);
        }

        return $value;
    }

    private function domainFromEmail(string $email): string
    {
        $email = strtolower(trim($email));
        if (! str_contains($email, '@')) {
            return '';
        }

        return explode('@', $email, 2)[1] ?? '';
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.mail_portal.url'), '/');
    }

    private function token(): string
    {
        return (string) config('services.mail_portal.token');
    }
}
