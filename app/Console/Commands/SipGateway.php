<?php

namespace App\Console\Commands;

use App\Models\PhoneNumber;
use App\Services\ConversationPathInboundService;
use App\Services\ConversationPathService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MaX UC / Perimeta registration and one inbound call.
 *
 * Does not register on startup. POST /register on 127.0.0.1:9515 after it is running.
 * Audio for an assigned path goes to the existing bare-server Twilio media socket.
 */
class SipGateway extends Command
{
    protected $signature = 'sip:gateway {--port=9515}';

    protected $description = 'Register a SIP (Max UC) line and bridge one inbound call to a conversation path';

    private bool $stopping = false;

    /** @var resource|null */
    private $http;

    /** @var array<int, array{sock: resource, buf: string}> */
    private array $httpClients = [];

    /** @var resource|null */
    private $sip;

    private string $sipBuf = '';

    /** @var resource|null */
    private $contactUdp;

    /** @var resource|null */
    private $rtp;

    /** @var resource|null */
    private $ws;

    private string $wsBuf = '';

    private string $token = '';

    private ?array $line = null;

    private int $cseq = 1;

    private string $regCallId = '';

    private string $regFromTag = '';

    private int $authNc = 0;

    private ?int $refreshAt = null;

    private bool $registered = false;

    private ?array $call = null;

    private string $playRemainder = '';

    /** @var array<int, string> */
    private array $playQueue = [];

    private float $nextRtpAt = 0;

    private bool $rtpTalk = false;

    public function handle(): int
    {
        $this->token = (string) env('SIP_GATEWAY_TOKEN', '');
        if ($this->token === '') {
            $path = storage_path('app/sip-gateway.token');
            $this->token = bin2hex(random_bytes(24));
            file_put_contents($path, $this->token);
            @chmod($path, 0600);
            $this->info('Control token written to storage/app/sip-gateway.token');
        }

        $port = (int) $this->option('port');
        $errno = 0;
        $errstr = '';
        $this->http = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
        if (! $this->http) {
            $this->error("Control API failed: {$errstr}");

            return 1;
        }
        stream_set_blocking($this->http, false);

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () {
                $this->stopping = true;
            });
            pcntl_signal(SIGINT, function () {
                $this->stopping = true;
            });
        }

        $this->info("SIP gateway listening on 127.0.0.1:{$port}. It will not register until POST /register.");

        while (! $this->stopping) {
            $read = [$this->http];
            foreach ($this->httpClients as $client) {
                $read[] = $client['sock'];
            }
            if (is_resource($this->sip)) {
                $read[] = $this->sip;
            }
            if (is_resource($this->rtp)) {
                $read[] = $this->rtp;
            }
            if (is_resource($this->ws)) {
                $read[] = $this->ws;
            }
            if (is_resource($this->contactUdp)) {
                $read[] = $this->contactUdp;
            }

            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 20000);
            if ($ready === false) {
                continue;
            }

            foreach ($read as $sock) {
                if ($sock === $this->http) {
                    $this->acceptHttp();
                } elseif ($this->isHttpClient($sock)) {
                    $this->readHttp($sock);
                } elseif ($sock === $this->sip) {
                    $this->readSip();
                } elseif ($sock === $this->rtp) {
                    $this->readRtp();
                } elseif ($sock === $this->ws) {
                    $this->readWs();
                }
            }

            $this->tick();
        }

        $this->unregister();
        $this->hangup('gateway stopping');
        $this->closeAll();
        $this->info('SIP gateway stopped.');

        return 0;
    }

    private function tick(): void
    {
        if ($this->line && $this->registered && $this->refreshAt && time() >= $this->refreshAt && is_resource($this->sip)) {
            $this->sendRegister(false);
        }
        $this->sendRtpFrame();
        $this->drainWs();
    }

    private function acceptHttp(): void
    {
        $sock = @stream_socket_accept($this->http, 0);
        if (! $sock) {
            return;
        }
        stream_set_blocking($sock, false);
        $this->httpClients[(int) $sock] = ['sock' => $sock, 'buf' => ''];
    }

    private function isHttpClient($sock): bool
    {
        return isset($this->httpClients[(int) $sock]);
    }

    private function readHttp($sock): void
    {
        $id = (int) $sock;
        $chunk = fread($sock, 8192);
        if ($chunk === '' || $chunk === false) {
            unset($this->httpClients[$id]);
            fclose($sock);

            return;
        }
        $this->httpClients[$id]['buf'] .= $chunk;
        $buf = $this->httpClients[$id]['buf'];
        $pos = strpos($buf, "\r\n\r\n");
        if ($pos === false) {
            return;
        }
        $rawHeaders = substr($buf, 0, $pos);
        $body = substr($buf, $pos + 4);
        $length = 0;
        if (preg_match('/Content-Length:\s*(\d+)/i', $rawHeaders, $m)) {
            $length = (int) $m[1];
        }
        if (strlen($body) < $length) {
            return;
        }
        $body = substr($body, 0, $length);
        unset($this->httpClients[$id]);
        $this->dispatchHttp($sock, $rawHeaders, $body);
        fclose($sock);
    }

    private function dispatchHttp($sock, string $rawHeaders, string $body): void
    {
        $first = strtok($rawHeaders, "\r\n") ?: '';
        if (! preg_match('#^(GET|POST)\s+(\S+)#', $first, $m)) {
            $this->httpJson($sock, 400, ['ok' => false, 'error' => 'Bad request']);

            return;
        }
        $token = '';
        if (preg_match('/X-Sip-Token:\s*(\S+)/i', $rawHeaders, $tm)) {
            $token = $tm[1];
        }
        if (! hash_equals($this->token, $token)) {
            $this->httpJson($sock, 401, ['ok' => false, 'error' => 'Unauthorized']);

            return;
        }

        $path = parse_url($m[2], PHP_URL_PATH) ?: $m[2];
        try {
            if ($m[1] === 'GET' && $path === '/status') {
                $this->httpJson($sock, 200, $this->status());

                return;
            }
            if ($m[1] === 'POST' && $path === '/register') {
                $payload = json_decode($body, true);
                if (! is_array($payload)) {
                    $this->httpJson($sock, 422, ['ok' => false, 'error' => 'JSON body required']);

                    return;
                }
                $this->httpJson($sock, 200, $this->beginRegister($payload));

                return;
            }
            if ($m[1] === 'POST' && $path === '/unregister') {
                $this->unregister();
                $this->httpJson($sock, 200, ['ok' => true, 'registered' => false]);

                return;
            }
        } catch (Throwable $e) {
            Log::error('SIP gateway control error', ['message' => $e->getMessage()]);
            $this->httpJson($sock, 500, ['ok' => false, 'error' => $e->getMessage()]);

            return;
        }

        $this->httpJson($sock, 404, ['ok' => false, 'error' => 'Not found']);
    }

    private function httpJson($sock, int $code, array $payload): void
    {
        $json = json_encode($payload);
        $reason = [200 => 'OK', 400 => 'Bad Request', 401 => 'Unauthorized', 404 => 'Not Found', 422 => 'Unprocessable Entity', 500 => 'Error'][$code] ?? 'OK';
        $head = "HTTP/1.1 {$code} {$reason}\r\nContent-Type: application/json\r\nContent-Length: ".strlen($json)."\r\nConnection: close\r\n\r\n";
        fwrite($sock, $head.$json);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function beginRegister(array $payload): array
    {
        if (isset($payload['phone_number_id'])) {
            $row = PhoneNumber::query()->find($payload['phone_number_id']);
            if (! $row || $row->provider !== PhoneNumber::PROVIDER_SIP_MAX_UC) {
                return ['ok' => false, 'error' => 'SIP line not found'];
            }
            if (! $row->is_active || ! $row->allowsInbound()) {
                return ['ok' => false, 'error' => 'Line is off or not inbound'];
            }
            $settings = is_array($row->settings) ? $row->settings : [];
            $password = (string) $row->secret;
            $user = preg_replace('/\D+/', '', (string) ($settings['username'] ?? $row->number)) ?: '';
            $this->line = [
                'id' => $row->id,
                'user' => $user,
                'password' => $password,
                'host' => (string) ($settings['host'] ?? ''),
                'port' => (int) ($settings['port'] ?? 5060),
                'transport' => strtolower((string) ($settings['transport'] ?? 'tcp')),
                'realm' => (string) ($settings['realm'] ?? ($settings['host'] ?? '')),
                'contact_port' => (int) ($settings['contact_port'] ?? 5070),
                'expires' => max(3600, (int) ($settings['expires'] ?? 3600)),
                'public_did' => preg_replace('/\D+/', '', (string) ($settings['public_did'] ?? '')) ?: '',
            ];
        } else {
            $user = preg_replace('/\D+/', '', (string) ($payload['user'] ?? '')) ?: '';
            $this->line = [
                'id' => null,
                'user' => $user,
                'password' => (string) ($payload['password'] ?? ''),
                'host' => (string) ($payload['host'] ?? ''),
                'port' => (int) ($payload['port'] ?? 5060),
                'transport' => strtolower((string) ($payload['transport'] ?? 'tcp')),
                'realm' => (string) ($payload['realm'] ?? ($payload['host'] ?? '')),
                'contact_port' => (int) ($payload['contact_port'] ?? 5070),
                'expires' => max(3600, (int) ($payload['expires'] ?? 3600)),
                'public_did' => preg_replace('/\D+/', '', (string) ($payload['public_did'] ?? '')) ?: '',
            ];
        }

        if ($this->line['user'] === '' || $this->line['password'] === '' || $this->line['host'] === '') {
            $this->line = null;

            return ['ok' => false, 'error' => 'User, password, and host are required'];
        }
        if ($this->line['transport'] !== 'tcp') {
            $this->line = null;

            return ['ok' => false, 'error' => 'This gateway registers over TCP'];
        }

        $this->hangup('new registration');
        $this->closeSip();
        $opened = $this->openSip();
        if (! $opened['ok']) {
            return $opened;
        }
        $this->regCallId = bin2hex(random_bytes(8)).'@'.$this->line['host'];
        $this->regFromTag = bin2hex(random_bytes(4));
        $this->cseq = 1;
        $this->authNc = 0;
        $this->sendRegister(false);

        return ['ok' => true, 'status' => 'registering', 'user' => $this->line['user'], 'host' => $this->line['host']];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    private function openSip(): array
    {
        $errno = 0;
        $errstr = '';
        $contact = @stream_socket_server('udp://0.0.0.0:'.$this->line['contact_port'], $errno, $errstr, STREAM_SERVER_BIND);
        if (! $contact) {
            return ['ok' => false, 'error' => 'Contact port '.$this->line['contact_port'].' is not available'];
        }
        stream_set_blocking($contact, false);
        $this->contactUdp = $contact;

        $fp = @stream_socket_client(
            'tcp://'.$this->line['host'].':'.$this->line['port'],
            $errno,
            $errstr,
            8
        );
        if (! $fp) {
            $this->closeSip();

            return ['ok' => false, 'error' => 'TCP connect failed: '.$errstr];
        }
        stream_set_blocking($fp, false);
        $this->sip = $fp;
        $this->sipBuf = '';

        return ['ok' => true];
    }

    private function sendRegister(bool $expire): void
    {
        if (! $this->line || ! is_resource($this->sip)) {
            return;
        }
        $local = $this->localIpPort();
        $ip = $this->line['received_ip'] ?? $local['ip'];
        $expires = $expire ? 0 : $this->line['expires'];
        $branch = 'z9hG4bK'.bin2hex(random_bytes(8));
        $uri = 'sip:'.$this->line['host'];
        $headers = [
            'Via' => 'SIP/2.0/TCP '.$local['ip'].':'.$local['port'].';branch='.$branch.';rport',
            'Max-Forwards' => '70',
            'From' => '<sip:'.$this->line['user'].'@'.$this->line['host'].'>;tag='.$this->regFromTag,
            'To' => '<sip:'.$this->line['user'].'@'.$this->line['host'].'>',
            'Call-ID' => $this->regCallId,
            'CSeq' => $this->cseq.' REGISTER',
            'Contact' => '<sip:'.$this->line['user'].'@'.$ip.':'.$this->line['contact_port'].';transport=tcp>;expires='.$expires,
            'Expires' => (string) $expires,
            'Allow' => 'INVITE, ACK, CANCEL, BYE, UPDATE, REFER, OPTIONS, INFO',
            'Supported' => 'outbound, path',
            'User-Agent' => 'MaX UC',
        ];
        if (! empty($this->line['challenge'])) {
            $headers['Authorization'] = $this->authorization('REGISTER', $uri, $this->line['challenge']);
        }
        $this->writeSip($this->sipMessage('REGISTER', $uri.' SIP/2.0', $headers));
        $this->cseq++;
        if (! $expire) {
            $this->refreshAt = time() + max(60, $expires - 600);
        }
    }

    /**
     * @param  array<string, string>  $challenge
     */
    private function authorization(string $method, string $uri, array $challenge): string
    {
        $this->authNc++;
        $nc = sprintf('%08x', $this->authNc);
        $cnonce = bin2hex(random_bytes(8));
        $realm = $challenge['realm'] ?? $this->line['realm'];
        $nonce = $challenge['nonce'] ?? '';
        $ha1 = md5($this->line['user'].':'.$realm.':'.$this->line['password']);
        $ha2 = md5($method.':'.$uri);
        $response = md5($ha1.':'.$nonce.':'.$nc.':'.$cnonce.':auth:'.$ha2);

        return 'Digest username="'.$this->line['user'].'", realm="'.$realm.'", nonce="'.$nonce.'", uri="'.$uri.'", response="'.$response.'", algorithm=MD5, qop=auth, nc='.$nc.', cnonce="'.$cnonce.'"';
    }

    private function readSip(): void
    {
        $chunk = fread($this->sip, 65535);
        if ($chunk === '' || $chunk === false) {
            $meta = stream_get_meta_data($this->sip);
            if (! empty($meta['eof'])) {
                Log::warning('SIP gateway TCP closed');
                $this->registered = false;
                $this->closeSipSocket();
            }

            return;
        }
        $this->sipBuf .= $chunk;
        foreach ($this->takeMessages($this->sipBuf) as $message) {
            $this->onSip($message);
        }
    }

    /**
     * @return array<int, array{start: string, headers: array<string, mixed>, body: string}>
     */
    private function takeMessages(string &$buf): array
    {
        $out = [];
        while (true) {
            $pos = strpos($buf, "\r\n\r\n");
            if ($pos === false) {
                break;
            }
            $head = substr($buf, 0, $pos);
            $length = 0;
            if (preg_match('/Content-Length:\s*(\d+)/i', $head, $m)) {
                $length = (int) $m[1];
            }
            if (strlen($buf) < $pos + 4 + $length) {
                break;
            }
            $body = substr($buf, $pos + 4, $length);
            $buf = substr($buf, $pos + 4 + $length);
            $out[] = $this->parseMessage($head, $body);
        }

        return $out;
    }

    /**
     * @return array{start: string, headers: array<string, mixed>, body: string}
     */
    private function parseMessage(string $head, string $body): array
    {
        $lines = preg_split("/\r\n/", $head) ?: [];
        $start = array_shift($lines) ?: '';
        $headers = [];
        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $name = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            if ($name === 'via') {
                $headers['via'][] = $value;
            } elseif (! isset($headers[$name])) {
                $headers[$name] = $value;
            }
        }

        return ['start' => $start, 'headers' => $headers, 'body' => $body];
    }

    /**
     * @param  array{start: string, headers: array<string, mixed>, body: string}  $message
     */
    private function onSip(array $message): void
    {
        $start = $message['start'];
        if (str_starts_with($start, 'SIP/2.0')) {
            $this->onResponse($message);

            return;
        }
        if (preg_match('/^INVITE\s+/i', $start)) {
            $this->onInvite($message);

            return;
        }
        if (preg_match('/^ACK\s+/i', $start)) {
            return;
        }
        if (preg_match('/^BYE\s+/i', $start)) {
            $this->reply($message, 200, 'OK');
            $this->hangup('remote bye');

            return;
        }
        if (preg_match('/^CANCEL\s+/i', $start)) {
            $this->reply($message, 200, 'OK');
            if ($this->call && ($this->call['answered'] ?? false) === false) {
                $this->reply($this->call['invite'], 487, 'Request Terminated');
                $this->hangup('cancelled');
            }

            return;
        }
        if (preg_match('/^OPTIONS\s+/i', $start)) {
            $this->reply($message, 200, 'OK', ['Allow' => 'INVITE, ACK, CANCEL, BYE, UPDATE, REFER, OPTIONS, INFO']);

            return;
        }
        $this->reply($message, 405, 'Method Not Allowed');
    }

    /**
     * @param  array{start: string, headers: array<string, mixed>, body: string}  $message
     */
    private function onResponse(array $message): void
    {
        if (! preg_match('/SIP\/2\.0\s+(\d+)/', $message['start'], $m)) {
            return;
        }
        $code = (int) $m[1];
        $cseq = (string) ($message['headers']['cseq'] ?? '');
        if (! str_contains($cseq, 'REGISTER') || ! $this->line) {
            return;
        }
        $via = $message['headers']['via'][0] ?? '';
        if (preg_match('/received=([0-9.]+)/', $via, $ip)) {
            $this->line['received_ip'] = $ip[1];
        }
        if ($code === 401 || $code === 407) {
            if ($this->authNc >= 2) {
                Log::error('SIP registration was challenged again');

                return;
            }
            $www = (string) ($message['headers']['www-authenticate'] ?? $message['headers']['proxy-authenticate'] ?? '');
            $this->line['challenge'] = $this->digestParams($www);
            if (! empty($this->line['challenge']['realm'])) {
                $this->line['realm'] = $this->line['challenge']['realm'];
            }
            $this->sendRegister(false);

            return;
        }
        if ($code === 423) {
            $min = (int) ($message['headers']['min-expires'] ?? 3600);
            $this->line['expires'] = max(3600, $min);
            $this->sendRegister(false);

            return;
        }
        if ($code >= 200 && $code < 300) {
            $expires = $this->headerExpires($message);
            $this->registered = $expires > 0;
            $this->refreshAt = $this->registered ? time() + max(60, $expires - 600) : null;
            Log::info('SIP gateway register response', ['code' => $code, 'registered' => $this->registered]);
        }
    }

    /**
     * @param  array{start: string, headers: array<string, mixed>, body: string}  $message
     */
    private function headerExpires(array $message): int
    {
        if (preg_match('/expires=(\d+)/i', (string) ($message['headers']['contact'] ?? ''), $m)) {
            return (int) $m[1];
        }

        return (int) ($message['headers']['expires'] ?? 0);
    }

    /**
     * @return array<string, string>
     */
    private function digestParams(string $header): array
    {
        $out = [];
        if (preg_match_all('/(\w+)=("([^"]*)"|([^,\s]+))/', $header, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $out[strtolower($match[1])] = $match[3] !== '' ? $match[3] : ($match[4] ?? '');
            }
        }

        return $out;
    }

    /**
     * @param  array{start: string, headers: array<string, mixed>, body: string}  $message
     */
    private function onInvite(array $message): void
    {
        $callId = (string) ($message['headers']['call-id'] ?? '');
        $cseq = (int) ($message['headers']['cseq'] ?? 0);

        if ($this->call && $this->call['call_id'] === $callId) {
            if (($this->call['rtp_port'] ?? 0) === 0 || $cseq <= $this->call['cseq']) {
                if ($this->call['last_response'] !== '') {
                    $this->writeSip($this->call['last_response']);
                }

                return;
            }
            $this->answerInvite($message, true);

            return;
        }

        if ($this->call) {
            $this->reply($message, 486, 'Busy Here');

            return;
        }

        if (! $this->line) {
            $this->reply($message, 480, 'Temporarily Unavailable');

            return;
        }

        $this->call = [
            'call_id' => $callId,
            'cseq' => $cseq,
            'invite' => $message,
            'answered' => false,
            'last_response' => '',
            'from' => (string) ($message['headers']['from'] ?? ''),
            'to' => (string) ($message['headers']['to'] ?? ''),
            'contact' => $this->sipUri((string) ($message['headers']['contact'] ?? '')),
            'remote_ip' => '',
            'remote_port' => 0,
            'rtp_port' => 0,
            'ssrc' => random_int(1, 0x7fffffff),
            'seq' => random_int(0, 65535),
            'timestamp' => random_int(0, 0x7fffffff),
            'path_id' => null,
            'session' => [],
        ];
        $this->reply($message, 100, 'Trying');
        $toUser = $this->sipUser($message['start']);
        if ($toUser === '') {
            $toUser = $this->sipUser((string) ($message['headers']['to'] ?? ''));
        }
        $fromUser = $this->sipUser((string) ($message['headers']['from'] ?? ''));
        $pathId = $this->pathFor($toUser);
        if (! $pathId) {
            $this->reply($message, 404, 'Not Found');
            Log::info('SIP INVITE has no conversation path', ['to' => $toUser]);
            $this->call = null;

            return;
        }

        $mediaId = 'sip'.bin2hex(random_bytes(8));
        $session = app(ConversationPathService::class)->openSipSession($pathId, $fromUser, $toUser, $mediaId);
        if (! ($session['ok'] ?? false)) {
            $this->reply($message, 480, 'Temporarily Unavailable');
            Log::info('SIP path cannot stream', ['path_id' => $pathId, 'reason' => $session['reason'] ?? '']);
            $this->call = null;

            return;
        }

        $rtp = $this->bindRtp();
        if (! $rtp) {
            $this->call['session'] = $session;
            $this->reply($message, 480, 'Temporarily Unavailable');
            $this->hangup('rtp bind failed');

            return;
        }

        $remote = $this->sdpMedia($message['body']);
        $this->call['remote_ip'] = $remote['ip'];
        $this->call['remote_port'] = $remote['port'];
        $this->call['rtp_port'] = $rtp['port'];
        $this->call['path_id'] = $pathId;
        $this->call['session'] = $session;
        $this->reply($message, 180, 'Ringing');
        $this->answerInvite($message, false);
        $this->connectMedia($session);
    }

    /**
     * @param  array{start: string, headers: array<string, mixed>, body: string}  $message
     */
    private function answerInvite(array $message, bool $reinvite): void
    {
        if (! $this->call) {
            return;
        }
        if ($reinvite) {
            $remote = $this->sdpMedia($message['body']);
            if ($remote['ip'] !== '' && $remote['port'] > 0) {
                $this->call['remote_ip'] = $remote['ip'];
                $this->call['remote_port'] = $remote['port'];
            }
            $this->call['cseq'] = (int) ($message['headers']['cseq'] ?? $this->call['cseq']);
            $this->call['invite'] = $message;
            $contact = $this->sipUri((string) ($message['headers']['contact'] ?? ''));
            if ($contact !== '') {
                $this->call['contact'] = $contact;
            }
        }
        $ip = $this->line['received_ip'] ?? $this->localIpPort()['ip'];
        $sdp = $this->sdp($ip, $this->call['rtp_port']);
        $this->reply($message, 200, 'OK', [
            'Contact' => '<sip:'.$this->line['user'].'@'.$ip.':'.$this->line['contact_port'].';transport=tcp>',
            'Content-Type' => 'application/sdp',
            'User-Agent' => 'MaX UC',
        ], $sdp);
        $this->call['answered'] = true;
        $this->call['to'] = $this->withTag((string) ($message['headers']['to'] ?? ''), $this->ourTag());
    }

    private function ourTag(): string
    {
        if (! isset($this->call['tag'])) {
            $this->call['tag'] = bin2hex(random_bytes(4));
        }

        return $this->call['tag'];
    }

    private function withTag(string $header, string $tag): string
    {
        if (preg_match('/;\s*tag=/i', $header)) {
            return $header;
        }

        return $header.';tag='.$tag;
    }

    private function pathFor(string $user): ?int
    {
        $inbound = app(ConversationPathInboundService::class);
        $pathId = $inbound->findPathIdByTo($user);
        if ($pathId) {
            return $pathId;
        }
        $did = $this->line['public_did'] ?? '';
        if ($did !== '' && $this->sameNumber($user, $this->line['user'])) {
            return $inbound->findPathIdByTo($did);
        }

        return null;
    }

    private function sameNumber(string $a, string $b): bool
    {
        $a = substr(preg_replace('/\D+/', '', $a) ?: '', -10);
        $b = substr(preg_replace('/\D+/', '', $b) ?: '', -10);

        return $a !== '' && $a === $b;
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function connectMedia(array $session): void
    {
        $url = (string) ($session['websocket_url'] ?? '');
        $parts = parse_url($url);
        if (! $parts || empty($parts['host']) || empty($parts['path'])) {
            Log::error('SIP gateway missing websocket url');

            return;
        }
        $port = (int) ($parts['port'] ?? 443);
        $errno = 0;
        $errstr = '';
        $context = stream_context_create([
            'ssl' => [
                'SNI_enabled' => true,
                'peer_name' => $parts['host'],
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $fp = @stream_socket_client('ssl://'.$parts['host'].':'.$port, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $context);
        if (! $fp) {
            Log::error('SIP gateway websocket connect failed', ['error' => $errstr]);

            return;
        }
        stream_set_blocking($fp, false);
        $key = base64_encode(random_bytes(16));
        $path = $parts['path'];
        $req = "GET {$path} HTTP/1.1\r\nHost: {$parts['host']}:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n";
        fwrite($fp, $req);
        $this->ws = $fp;
        $this->wsBuf = '';
        $this->call['ws_wait'] = true;
        $this->call['stream_sid'] = (string) ($session['stream_sid'] ?? '');
        $this->call['media_id'] = (string) ($session['call_sid'] ?? '');
        $this->playQueue = [];
        $this->playRemainder = '';
    }

    private function readWs(): void
    {
        $chunk = fread($this->ws, 65535);
        if ($chunk === '' || $chunk === false) {
            $meta = stream_get_meta_data($this->ws);
            if (! empty($meta['eof'])) {
                $this->closeWs();
            }

            return;
        }
        if (! empty($this->call['ws_wait'])) {
            $this->wsBuf .= $chunk;
            $pos = strpos($this->wsBuf, "\r\n\r\n");
            if ($pos === false) {
                return;
            }
            $head = substr($this->wsBuf, 0, $pos);
            $this->wsBuf = substr($this->wsBuf, $pos + 4);
            $this->call['ws_wait'] = false;
            if (! str_contains($head, '101')) {
                Log::error('SIP gateway websocket upgrade failed');
                $this->closeWs();

                return;
            }
            $this->sendStart();
        } else {
            $this->wsBuf .= $chunk;
        }
        $this->drainWs();
    }

    private function sendStart(): void
    {
        if (! $this->call || ! is_resource($this->ws)) {
            return;
        }
        $sid = $this->call['stream_sid'];
        $this->wsSend([
            'event' => 'connected',
            'protocol' => 'Call',
            'version' => '1.0.0',
        ]);
        $this->wsSend([
            'event' => 'start',
            'sequenceNumber' => '1',
            'streamSid' => $sid,
            'start' => [
                'streamSid' => $sid,
                'callSid' => $this->call['media_id'],
                'tracks' => ['inbound'],
                'mediaFormat' => [
                    'encoding' => 'audio/x-mulaw',
                    'sampleRate' => 8000,
                    'channels' => 1,
                ],
            ],
        ]);
    }

    private function drainWs(): void
    {
        if (! is_resource($this->ws) || ! empty($this->call['ws_wait'])) {
            return;
        }
        while (($frame = $this->takeFrame($this->wsBuf)) !== null) {
            if ($frame['opcode'] === 8) {
                $this->closeWs();

                return;
            }
            if ($frame['opcode'] === 9) {
                $this->wsFrame(10, $frame['payload']);
                continue;
            }
            if ($frame['opcode'] !== 1) {
                continue;
            }
            $data = json_decode($frame['payload'], true);
            if (! is_array($data) || ($data['event'] ?? '') !== 'media') {
                continue;
            }
            $raw = base64_decode((string) ($data['media']['payload'] ?? ''), true);
            if ($raw === false || $raw === '') {
                continue;
            }
            $this->enqueueAudio($raw);
        }
    }

    private function enqueueAudio(string $mulaw): void
    {
        $buf = $this->playRemainder.$mulaw;
        $len = strlen($buf);
        $frames = intdiv($len, 160);
        for ($i = 0; $i < $frames; $i++) {
            $this->playQueue[] = substr($buf, $i * 160, 160);
        }
        $this->playRemainder = substr($buf, $frames * 160);
        while (count($this->playQueue) > 1500) {
            array_shift($this->playQueue);
        }
    }

    /**
     * @return array{opcode: int, payload: string}|null
     */
    private function takeFrame(string &$buf): ?array
    {
        if (strlen($buf) < 2) {
            return null;
        }
        $b1 = ord($buf[0]);
        $b2 = ord($buf[1]);
        $opcode = $b1 & 0x0f;
        $masked = ($b2 & 0x80) !== 0;
        $len = $b2 & 0x7f;
        $offset = 2;
        if ($len === 126) {
            if (strlen($buf) < 4) {
                return null;
            }
            $len = unpack('n', substr($buf, 2, 2))[1];
            $offset = 4;
        } elseif ($len === 127) {
            if (strlen($buf) < 10) {
                return null;
            }
            $len = unpack('J', substr($buf, 2, 8))[1];
            $offset = 10;
        }
        $maskLen = $masked ? 4 : 0;
        if (strlen($buf) < $offset + $maskLen + $len) {
            return null;
        }
        $mask = $masked ? substr($buf, $offset, 4) : '';
        $payload = substr($buf, $offset + $maskLen, $len);
        if ($masked) {
            $plain = '';
            for ($i = 0; $i < $len; $i++) {
                $plain .= $payload[$i] ^ $mask[$i % 4];
            }
            $payload = $plain;
        }
        $buf = substr($buf, $offset + $maskLen + $len);

        return ['opcode' => $opcode, 'payload' => $payload];
    }

    private function wsSend(array $payload): void
    {
        $this->wsFrame(1, json_encode($payload) ?: '{}');
    }

    private function wsFrame(int $opcode, string $payload): void
    {
        if (! is_resource($this->ws)) {
            return;
        }
        $len = strlen($payload);
        $mask = random_bytes(4);
        $header = chr(0x80 | $opcode);
        if ($len < 126) {
            $header .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $header .= chr(0x80 | 126).pack('n', $len);
        } else {
            $header .= chr(0x80 | 127).pack('J', $len);
        }
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        $this->writeAll($this->ws, $header.$mask.$masked);
    }

    private function readRtp(): void
    {
        $peer = '';
        $packet = stream_socket_recvfrom($this->rtp, 2048, 0, $peer);
        if ($packet === false || strlen($packet) < 12 || ! $this->call) {
            return;
        }
        $b0 = ord($packet[0]);
        $b1 = ord($packet[1]);
        if (($b0 >> 6) !== 2 || ($b1 & 0x7f) !== 0) {
            return;
        }
        if ($this->playQueue !== []) {
            return;
        }
        $cc = $b0 & 0x0f;
        $offset = 12 + ($cc * 4);
        if (($b0 & 0x10) !== 0) {
            if (strlen($packet) < $offset + 4) {
                return;
            }
            $extLen = unpack('n', substr($packet, $offset + 2, 2))[1];
            $offset += 4 + ($extLen * 4);
        }
        if (strlen($packet) <= $offset) {
            return;
        }
        $payload = substr($packet, $offset);
        if (($b0 & 0x20) !== 0 && $payload !== '') {
            $pad = ord($payload[strlen($payload) - 1]);
            if ($pad > 0 && $pad < strlen($payload)) {
                $payload = substr($payload, 0, -$pad);
            }
        }
        if (preg_match('/^([0-9.]+):(\d+)$/', $peer, $m)) {
            $this->call['remote_ip'] = $m[1];
            $this->call['remote_port'] = (int) $m[2];
        }
        if (! is_resource($this->ws) || ! empty($this->call['ws_wait'])) {
            return;
        }
        $this->wsSend([
            'event' => 'media',
            'streamSid' => $this->call['stream_sid'],
            'media' => ['payload' => base64_encode($payload)],
        ]);
    }

    private function sendRtpFrame(): void
    {
        if (! $this->call || ! is_resource($this->rtp) || $this->playQueue === []) {
            $this->rtpTalk = false;

            return;
        }
        $now = microtime(true);
        if ($this->nextRtpAt === 0.0) {
            $this->nextRtpAt = $now;
        }
        if ($now < $this->nextRtpAt) {
            return;
        }
        $ip = (string) ($this->call['remote_ip'] ?? '');
        $port = (int) ($this->call['remote_port'] ?? 0);
        if ($ip === '' || $port <= 0) {
            return;
        }
        $frame = array_shift($this->playQueue);
        if ($frame !== null) {
            $marker = $this->rtpTalk ? 0 : 0x80;
            $this->rtpTalk = true;
            $header = pack(
                'CCnNN',
                0x80,
                $marker,
                $this->call['seq'] & 0xffff,
                $this->call['timestamp'] & 0xffffffff,
                $this->call['ssrc'] & 0xffffffff
            );
            stream_socket_sendto($this->rtp, $header.$frame, 0, $ip.':'.$port);
            $this->call['seq'] = ($this->call['seq'] + 1) & 0xffff;
            $this->call['timestamp'] = ($this->call['timestamp'] + 160) & 0xffffffff;
        }
        $this->nextRtpAt += 0.02;
        if ($this->nextRtpAt < $now - 0.1) {
            $this->nextRtpAt = $now;
        }
    }

    /**
     * @return array{port: int}|null
     */
    private function bindRtp(): ?array
    {
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_server('udp://0.0.0.0:0', $errno, $errstr, STREAM_SERVER_BIND);
        if (! $sock) {
            Log::error('SIP gateway RTP bind failed', ['error' => $errstr]);

            return null;
        }
        stream_set_blocking($sock, false);
        $this->rtp = $sock;
        $name = stream_socket_get_name($sock, false) ?: '';
        $port = (int) substr(strrchr($name, ':') ?: ':0', 1);

        return ['port' => $port];
    }

    /**
     * @return array{ip: string, port: int}
     */
    private function sdpMedia(string $sdp): array
    {
        $ip = '';
        $port = 0;
        if (preg_match('/c=IN IP4 ([0-9.]+)/', $sdp, $m)) {
            $ip = $m[1];
        }
        if (preg_match('/m=audio (\d+)/', $sdp, $m)) {
            $port = (int) $m[1];
        }

        return ['ip' => $ip, 'port' => $port];
    }

    private function sdp(string $ip, int $port): string
    {
        $sess = time();

        return implode("\r\n", [
            'v=0',
            'o=- '.$sess.' '.($this->call['sdp_version'] = ($this->call['sdp_version'] ?? $sess) + 1).' IN IP4 '.$ip,
            's=RichBot',
            'c=IN IP4 '.$ip,
            't=0 0',
            'm=audio '.$port.' RTP/AVP 0',
            'a=rtpmap:0 PCMU/8000',
            'a=ptime:20',
            'a=sendrecv',
            '',
        ]);
    }

    /**
     * @param  array{start: string, headers: array<string, mixed>, body: string}  $request
     * @param  array<string, string>  $extra
     */
    private function reply(array $request, int $code, string $reason, array $extra = [], string $body = ''): void
    {
        $headers = [];
        foreach ($request['headers']['via'] ?? [] as $via) {
            $headers[] = 'Via: '.$via;
        }
        $to = (string) ($request['headers']['to'] ?? '');
        $sameCall = $this->call && (($request['headers']['call-id'] ?? '') === $this->call['call_id']);
        if ($code >= 180 && $sameCall) {
            $to = $this->withTag($to, $this->ourTag());
        }
        $headers[] = 'From: '.($request['headers']['from'] ?? '');
        $headers[] = 'To: '.$to;
        $headers[] = 'Call-ID: '.($request['headers']['call-id'] ?? '');
        $headers[] = 'CSeq: '.($request['headers']['cseq'] ?? '');
        foreach ($extra as $name => $value) {
            $headers[] = $name.': '.$value;
        }
        $headers[] = 'Content-Length: '.strlen($body);
        $raw = 'SIP/2.0 '.$code.' '.$reason."\r\n".implode("\r\n", $headers)."\r\n\r\n".$body;
        if ($sameCall) {
            $this->call['last_response'] = $raw;
        }
        $this->writeSip($raw);
    }

    /**
     * @param  array<string, string>  $headers
     */
    /**
     * @param  array<string, string>  $headers
     */
    private function sipMessage(string $method, string $uri, array $headers, string $body = ''): string
    {
        $uri = trim((string) preg_replace('/\s+SIP\/2\.0$/', '', $uri));
        $lines = [$method.' '.$uri.' SIP/2.0'];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $lines[] = 'Content-Length: '.strlen($body);

        return implode("\r\n", $lines)."\r\n\r\n".$body;
    }

    private function writeAll($sock, string $data): void
    {
        if (! is_resource($sock) || $data === '') {
            return;
        }
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $wrote = fwrite($sock, substr($data, $offset));
            if ($wrote === false || $wrote === 0) {
                break;
            }
            $offset += $wrote;
        }
    }

    private function writeSip(string $raw): void
    {
        if (! is_resource($this->sip)) {
            return;
        }
        $this->writeAll($this->sip, $raw);
        $safe = preg_replace('/Authorization:[^\r\n]+/i', 'Authorization: Digest redacted', $raw) ?? $raw;
        Log::debug('SIP gateway send', ['bytes' => strlen($raw), 'first' => strtok($safe, "\r")]);
    }

    private function sipUser(string $value): string
    {
        if (preg_match('/sip:([^@;>\s]+)/i', $value, $m)) {
            return rawurldecode($m[1]);
        }

        return '';
    }

    private function sipUri(string $value): string
    {
        if (preg_match('/<(sip:[^>]+)>/i', $value, $m)) {
            return $m[1];
        }
        if (preg_match('/(sip:\S+)/i', $value, $m)) {
            return rtrim($m[1], '>;');
        }

        return '';
    }

    /**
     * @return array{ip: string, port: int}
     */
    private function localIpPort(): array
    {
        $name = is_resource($this->sip) ? (stream_socket_get_name($this->sip, false) ?: '') : '';
        if (preg_match('/^([0-9.]+):(\d+)$/', $name, $m)) {
            return ['ip' => $m[1], 'port' => (int) $m[2]];
        }

        return ['ip' => '127.0.0.1', 'port' => $this->line['contact_port'] ?? 5070];
    }

    private function unregister(): void
    {
        if ($this->line && is_resource($this->sip) && $this->registered) {
            $this->sendRegister(true);
            $deadline = microtime(true) + 1.5;
            while (microtime(true) < $deadline && is_resource($this->sip)) {
                $read = [$this->sip];
                $write = null;
                $except = null;
                $n = @stream_select($read, $write, $except, 0, 200000);
                if ($n) {
                    $this->readSip();
                }
                if (! $this->registered) {
                    break;
                }
            }
        }
        $this->registered = false;
        $this->refreshAt = null;
        if ($this->line) {
            unset($this->line['password'], $this->line['challenge']);
        }
        $this->closeSip();
    }

    private function hangup(string $reason): void
    {
        if (! $this->call) {
            return;
        }
        if (! empty($this->call['answered']) && is_resource($this->sip) && $this->line) {
            $this->sendBye();
        }
        if (is_resource($this->ws) && empty($this->call['ws_wait'])) {
            $this->wsSend([
                'event' => 'stop',
                'streamSid' => $this->call['stream_sid'] ?? '',
            ]);
        }
        $pid = (int) ($this->call['session']['pid'] ?? 0);
        if ($pid > 0 && function_exists('posix_kill')) {
            @posix_kill($pid, 15);
        }
        Log::info('SIP gateway call ended', ['reason' => $reason, 'path_id' => $this->call['path_id'] ?? null]);
        $this->call = null;
        $this->playQueue = [];
        $this->playRemainder = '';
        $this->closeWs();
        if (is_resource($this->rtp)) {
            fclose($this->rtp);
            $this->rtp = null;
        }
    }

    private function sendBye(): void
    {
        $local = $this->localIpPort();
        $ip = $this->line['received_ip'] ?? $local['ip'];
        $branch = 'z9hG4bK'.bin2hex(random_bytes(8));
        $from = $this->withTag($this->call['to'], $this->ourTag());
        $to = $this->call['from'];
        $contact = (string) ($this->call['contact'] ?? '');
        $request = $contact !== '' ? $contact.' SIP/2.0' : 'sip:'.$this->sipUser($to).'@'.$this->line['host'].' SIP/2.0';
        $headers = [
            'Via' => 'SIP/2.0/TCP '.$local['ip'].':'.$local['port'].';branch='.$branch.';rport',
            'Max-Forwards' => '70',
            'From' => $from,
            'To' => $to,
            'Call-ID' => $this->call['call_id'],
            'CSeq' => $this->cseq.' BYE',
            'User-Agent' => 'MaX UC',
        ];
        $this->cseq++;
        $this->writeSip($this->sipMessage('BYE', $request, $headers));
    }

    /**
     * @return array<string, mixed>
     */
    private function status(): array
    {
        return [
            'ok' => true,
            'registered' => $this->registered,
            'user' => $this->line['user'] ?? null,
            'host' => $this->line['host'] ?? null,
            'call' => $this->call ? [
                'path_id' => $this->call['path_id'],
                'answered' => $this->call['answered'],
                'conversation_id' => $this->call['session']['conversation_id'] ?? null,
            ] : null,
        ];
    }

    private function closeSip(): void
    {
        $this->closeSipSocket();
        if (is_resource($this->contactUdp)) {
            fclose($this->contactUdp);
            $this->contactUdp = null;
        }
    }

    private function closeSipSocket(): void
    {
        if (is_resource($this->sip)) {
            fclose($this->sip);
        }
        $this->sip = null;
        $this->sipBuf = '';
    }

    private function closeWs(): void
    {
        if (is_resource($this->ws)) {
            fclose($this->ws);
        }
        $this->ws = null;
        $this->wsBuf = '';
    }

    private function closeAll(): void
    {
        $this->closeWs();
        $this->closeSip();
        if (is_resource($this->rtp)) {
            fclose($this->rtp);
        }
        foreach ($this->httpClients as $client) {
            fclose($client['sock']);
        }
        $this->httpClients = [];
        if (is_resource($this->http)) {
            fclose($this->http);
        }
    }
}
