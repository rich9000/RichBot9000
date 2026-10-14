<?php

namespace App\Http\Controllers;

use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Twilio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Twilio\Rest\Client;

class SmsController extends Controller
{
    public function index(Request $request)
    {
        $smsMessages = SmsMessage::with('user:id,name,email,phone_number')
            ->orderByDesc('created_at')
            ->limit(300)
            ->get();

        $this->refreshOpenStatuses($smsMessages);

        if ($request->wantsJson() || $request->expectsJson()) {
            return response()->json($smsMessages);
        }

        return view('sms.index');
    }

    public function send(Request $request)
    {
        $validated = $request->validate([
            'to' => 'required|string|max:20',
            'body' => 'required|string|max:1600',
            'from' => 'nullable|string|max:20',
        ]);

        $result = Twilio::sendSms($validated['to'], $validated['body'], $validated['from'] ?? null);
        if (!($result['success'] ?? false)) {
            return response()->json([
                'message' => $result['error'] ?? 'Failed to send SMS',
            ], 422);
        }

        $row = !empty($result['sms_id'])
            ? SmsMessage::with('user:id,name,email,phone_number')->find($result['sms_id'])
            : null;

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'sid' => $result['sid'] ?? null,
            'sms' => $row,
        ]);
    }

    public function statusCallback(Request $request)
    {
        $sid = (string) $request->input('MessageSid', '');
        $status = (string) $request->input('MessageStatus', '');
        if ($sid !== '' && $status !== '') {
            SmsMessage::where('twilio_sid', $sid)->update(['status' => $status]);
        }

        return response('', 204);
    }

    public function status()
    {
        $sid = config('services.twilio.sid') ?: env('TWILIO_SID');
        $token = config('services.twilio.token') ?: env('TWILIO_TOKEN');
        $from = \App\Models\PhoneNumber::twilioCallerId();
        $configured = (bool) ($sid && $token && $from);

        $balance = null;
        $numbers = [];
        if ($configured) {
            try {
                $twilio = new Twilio();
                $balance = $twilio->getTwilioBalance();
            } catch (\Throwable $e) {
                $balance = null;
            }
            try {
                $client = new Client($sid, $token);
                foreach ($client->incomingPhoneNumbers->read([], 20) as $number) {
                    $caps = $number->capabilities;
                    $smsCapable = is_array($caps)
                        ? (bool) ($caps['sms'] ?? false)
                        : (bool) ($caps->sms ?? false);
                    $numbers[] = [
                        'phone_number' => $number->phoneNumber,
                        'friendly_name' => $number->friendlyName,
                        'sms' => $smsCapable,
                    ];
                }
            } catch (\Throwable $e) {
                $numbers = [];
            }
        }

        return response()->json([
            'configured' => $configured,
            'from' => $from,
            'account_sid' => $sid ? ('…'.substr($sid, -4)) : null,
            'balance' => $balance,
            'numbers' => $numbers,
            'incoming_webhook' => url('/sms/reply'),
        ]);
    }

    public function twilioLog()
    {
        $sid = config('services.twilio.sid') ?: env('TWILIO_SID');
        $token = config('services.twilio.token') ?: env('TWILIO_TOKEN');
        if (!$sid || !$token) {
            return response()->json(['message' => 'SMS is not configured'], 422);
        }

        try {
            $client = new Client($sid, $token);
            $rows = [];
            foreach ($client->messages->read([], 40) as $message) {
                    $date = $message->dateSent ?: $message->dateCreated;
                    $rows[] = [
                        'sid' => $message->sid,
                        'from' => $message->from,
                        'to' => $message->to,
                        'body' => $message->body,
                        'status' => $message->status,
                        'direction' => $message->direction,
                        'error_code' => $message->errorCode,
                        'created_at' => $date ? $date->format(DATE_ATOM) : null,
                    ];
            }
            return response()->json($rows);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function handleReply(Request $request)
    {
        $messageBody = $request->input('Body');
        $from = $request->input('From');
        $to = $request->input('To');

        Log::info("SMS From: $from To: $to $messageBody");

        $fromNumber = preg_replace('/[^+\d]/', '', (string) $from);
        $fromDigits = substr(preg_replace('/\D/', '', (string) $from), -10);

        $user = User::where('phone_number', $fromDigits)
            ->orWhere('phone_number', $fromNumber)
            ->first();

        $optInKeywords = ['START', 'YES', 'OPTIN', 'SUBSCRIBE'];
        $optOutKeywords = ['STOP', 'UNSUBSCRIBE', 'OPTOUT', 'QUIT'];
        $messageUpper = strtoupper(trim((string) $messageBody));
        $replyMessage = 'Thank you for your message.';

        if ($user && in_array($messageUpper, $optInKeywords, true)) {
            if (\Schema::hasColumn('users', 'receive_sms')) {
                $user->update(['receive_sms' => true]);
            }
            $replyMessage = 'You have successfully opted in to receive SMS notifications.';
        } elseif ($user && in_array($messageUpper, $optOutKeywords, true)) {
            if (\Schema::hasColumn('users', 'receive_sms')) {
                $user->update(['receive_sms' => false]);
            }
            $replyMessage = 'You have successfully opted out of SMS notifications.';
        }

        SmsMessage::create([
            'user_id' => $user?->id,
            'from_number' => $fromNumber ?: $from,
            'to_number' => $to,
            'body' => $messageBody,
            'direction' => 'incoming',
            'status' => 'received',
        ]);

        $result = Twilio::sendSms($fromNumber ?: $from, $replyMessage, $to);
        if (!($result['success'] ?? false)) {
            Log::error('Failed to send SMS reply: '.($result['error'] ?? 'unknown'));
        }

        return response('', 200)->header('Content-Type', 'text/xml');
    }

    private function refreshOpenStatuses($rows): void
    {
        $terminal = ['delivered', 'undelivered', 'failed', 'canceled', 'read', 'received'];
        $open = $rows->filter(function ($row) use ($terminal) {
            return $row->direction === 'outgoing'
                && !in_array(strtolower((string) $row->status), $terminal, true);
        });
        if ($open->isEmpty()) {
            return;
        }

        $sid = config('services.twilio.sid') ?: env('TWILIO_SID');
        $token = config('services.twilio.token') ?: env('TWILIO_TOKEN');
        if (!$sid || !$token) {
            return;
        }

        try {
            $client = new Client($sid, $token);
            foreach ($open as $row) {
                $match = $this->findTwilioMessage($client, $row);
                if (!$match || !$match->status) {
                    continue;
                }
                $row->status = (string) $match->status;
                if (!empty($match->sid)) {
                    $row->twilio_sid = $match->sid;
                }
                $row->save();
            }
        } catch (\Throwable $e) {
            Log::warning('SMS status refresh failed: '.$e->getMessage());
        }
    }

    private function findTwilioMessage(Client $client, SmsMessage $row)
    {
        if ($row->twilio_sid) {
            try {
                return $client->messages($row->twilio_sid)->fetch();
            } catch (\Throwable $e) {
                return null;
            }
        }

        $to = $this->e164($row->to_number);
        if (!$to || !$row->created_at) {
            return null;
        }

        $best = null;
        $bestDelta = null;
        $options = [
            'to' => $to,
            'dateSentAfter' => $row->created_at->copy()->subMinutes(10)->toDateTime(),
        ];
        foreach ($client->messages->read($options, 30) as $message) {
            if (!$this->sameSms($row, $message)) {
                continue;
            }
            $when = $message->dateSent ?: $message->dateCreated;
            $delta = $when ? abs($row->created_at->getTimestamp() - $when->getTimestamp()) : 999999;
            if ($delta > 600) {
                continue;
            }
            if ($bestDelta === null || $delta < $bestDelta) {
                $best = $message;
                $bestDelta = $delta;
            }
        }

        return $best;
    }

    private function sameSms(SmsMessage $row, $message): bool
    {
        $body = trim(preg_replace('/\s+/', ' ', (string) $row->body));
        $remote = trim(preg_replace('/\s+/', ' ', (string) $message->body));
        if ($body === '' || $body !== $remote) {
            return false;
        }

        return $this->last10($row->from_number) === $this->last10($message->from)
            && $this->last10($row->to_number) === $this->last10($message->to);
    }

    private function last10(?string $number): string
    {
        return substr(preg_replace('/\D/', '', (string) $number), -10);
    }

    private function e164(?string $number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $number);
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) === 10) {
            $digits = '1'.$digits;
        }

        return '+'.$digits;
    }
}
