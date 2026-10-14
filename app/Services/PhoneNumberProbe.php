<?php

namespace App\Services;

use App\Models\ConversationPath;
use App\Models\PhoneNumber;
use Twilio\Rest\Client as TwilioClient;

class PhoneNumberProbe
{
    public function run(PhoneNumber $row): array
    {
        $path = $this->pathFor($row);
        $base = [
            'checked_at' => now()->toIso8601String(),
            'active' => (bool) $row->is_active,
            'is_default' => (bool) $row->is_default,
            'path' => $path,
            'websocket' => [
                'attached' => false,
                'note' => 'SIP is not registered from this page. An inbound SIP call can start the assigned path’s assistant on the bare server. Say and keypad steps still run only when Twilio fetches TwiML.',
            ],
        ];

        if ($row->provider === PhoneNumber::PROVIDER_SIP_MAX_UC) {
            $sip = $this->probeSip($row);

            return $base + [
                'ok' => (bool) $sip['reachable'],
                'summary' => $sip['summary'],
                'sip' => $sip,
            ];
        }

        $twilio = $this->probeTwilio($row);

        return $base + [
            'ok' => (bool) ($twilio['on_account'] ?? false),
            'summary' => $twilio['summary'],
            'twilio' => $twilio,
        ];
    }

    private function pathFor(PhoneNumber $row): ?array
    {
        $inbound = app(ConversationPathInboundService::class);
        foreach ($row->dialNumbers() as $number) {
            $id = $inbound->findPathIdByTo($number);
            if ($id) {
                $path = ConversationPath::query()->find($id);

                return [
                    'id' => $id,
                    'name' => $path?->name,
                ];
            }
        }

        return null;
    }

    private function probeTwilio(PhoneNumber $row): array
    {
        $sid = config('services.twilio.sid') ?: env('TWILIO_SID');
        $token = config('services.twilio.token') ?: env('TWILIO_TOKEN');
        if (! $sid || ! $token) {
            return [
                'on_account' => false,
                'summary' => 'Twilio credentials are not set.',
            ];
        }

        try {
            $client = new TwilioClient($sid, $token);
            foreach ($client->incomingPhoneNumbers->read([], 40) as $number) {
                if (! $this->sameNumber((string) $number->phoneNumber, $row->e164 ?: $row->number)) {
                    continue;
                }
                $caps = $number->capabilities;
                $voice = is_array($caps) ? (bool) ($caps['voice'] ?? false) : (bool) ($caps->voice ?? false);
                $sms = is_array($caps) ? (bool) ($caps['sms'] ?? false) : (bool) ($caps->sms ?? false);

                return [
                    'on_account' => true,
                    'friendly_name' => $number->friendlyName,
                    'phone_number' => $number->phoneNumber,
                    'voice' => $voice,
                    'sms' => $sms,
                    'voice_url' => $number->voiceUrl,
                    'sms_url' => $number->smsUrl,
                    'summary' => 'On the Twilio account. Voice webhook is set on the number in Twilio.',
                ];
            }
        } catch (\Throwable $e) {
            return [
                'on_account' => false,
                'summary' => 'Twilio lookup failed: '.$e->getMessage(),
            ];
        }

        return [
            'on_account' => false,
            'summary' => 'Not on this Twilio account.',
        ];
    }

    private function probeSip(PhoneNumber $row): array
    {
        $settings = $row->settings ?: [];
        $host = trim((string) ($settings['host'] ?? ''));
        $port = (int) ($settings['port'] ?? 5060) ?: 5060;
        $transport = (string) ($settings['transport'] ?? 'tcp');
        $result = [
            'host' => $host,
            'port' => $port,
            'transport' => $transport,
            'has_secret' => (string) ($row->getAttributes()['secret'] ?? '') !== '',
            'reachable' => false,
        ];
        if ($host === '') {
            $result['summary'] = 'No SIP host is saved.';

            return $result;
        }
        if ($transport !== 'tcp') {
            $result['summary'] = 'Saved as '.$transport.'. This test only opens a TCP connection and does not register.';

            return $result;
        }

        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($host, $port, $errno, $errstr, 4);
        if (is_resource($socket)) {
            fclose($socket);
            $result['reachable'] = true;
            $result['summary'] = 'TCP '.$host.':'.$port.' accepted a connection. The line is not registered.';

            return $result;
        }
        $result['summary'] = 'TCP '.$host.':'.$port.' did not answer'.($errstr ? ' ('.$errstr.')' : '').'.';

        return $result;
    }

    private function sameNumber(string $left, string $right): bool
    {
        $a = preg_replace('/\D+/', '', $left) ?: '';
        $b = preg_replace('/\D+/', '', $right) ?: '';
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $a = strlen($a) > 10 ? substr($a, -10) : $a;
        $b = strlen($b) > 10 ? substr($b, -10) : $b;

        return $a === $b;
    }
}
