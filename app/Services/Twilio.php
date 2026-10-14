<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Request;
use App\Models\AssistantFunction;
use Illuminate\Support\Facades\Log;
use Twilio\Rest\Client as TwilioClient;
use App\Models\Conversation;
use App\Models\PhoneNumber;
use App\Models\SmsMessage;


class Twilio
{


    var $sid;
    var $token;
    var $twilioNumber;
    var $targetNumber;
    public $client;

    function __construct($targetNumber = null, $sid = null, $token = null, $twilioNumber = '7853699633')
    {

        $this->sid = $sid ?? env('TWILIO_SID');
        $this->token = $token ?? env('TWILIO_TOKEN');
        $this->twilioNumber = $twilioNumber ?? env('TWILIO_FROM');
        $this->targetNumber = $targetNumber;
        $this->client = new TwilioClient($this->sid, $this->token);

    }

    function getTwilioBalance($sid = null, $token = null)
    {
        return $this->getTwilioBalanceInfo($sid, $token)['balance'] ?? null;
    }

    function getTwilioBalanceInfo($sid = null, $token = null): array
    {
        $sid = $sid ?? $this->sid;
        $token = $token ?? $this->token;

        $endpoint = "https://api.twilio.com/2010-04-01/Accounts/$sid/Balance.json";
        $client = new Client();
        $response = $client->get($endpoint, [
            'auth' => [
                $sid,
                $token,
            ],
        ]);

        $info = json_decode((string) $response->getBody(), true) ?: [];

        return [
            'balance' => $info['balance'] ?? null,
            'currency' => $info['currency'] ?? 'USD',
        ];
    }

    function sendTwilioText($msg, $targetNumber = null, $sid = null, $token = null, $twilioNumber = null)
    {
        $sid = $sid ?? $this->sid;
        $token = $token ?? $this->token;
        $twilioNumber = $twilioNumber ?? $this->twilioNumber;
        $targetNumber = $targetNumber ?? $this->targetNumber;

        try {
            $client = new TwilioClient($sid, $token);

            Log::info("Sending message: $msg to $targetNumber from $twilioNumber");

            $message = $client->messages->create(
                $targetNumber,
                [
                    'from' => $twilioNumber,
                    'body' => $msg
                ]
            );

            Log::info("Message sent successfully!");

            return $message;
        } catch (RequestException $e) {
            Log::error("Failed to send message: " . $e->getMessage());
            return false;
        }
    }



    public static function formatPhoneNumber(?string $number): ?string
    {
        if ($number === null || trim($number) === '') {
            return null;
        }

        $digits = preg_replace('/\D/', '', $number);
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) === 10) {
            $digits = '1'.$digits;
        }

        return '+'.$digits;
    }

    public static function sendSms(string $to, string $body, ?string $from = null): array
    {
        $to = self::formatPhoneNumber($to);
        $from = self::formatPhoneNumber($from ?: PhoneNumber::twilioCallerId());
        $sid = config('services.twilio.sid') ?: env('TWILIO_SID');
        $token = config('services.twilio.token') ?: env('TWILIO_TOKEN');

        if (!$to) {
            return ['success' => false, 'error' => 'Invalid destination phone number'];
        }
        if (!$from || !$sid || !$token) {
            return ['success' => false, 'error' => 'SMS is not configured'];
        }

        try {
            $client = new TwilioClient($sid, $token);
            $message = $client->messages->create($to, [
                'from' => $from,
                'body' => $body,
                'statusCallback' => url('/sms/status-callback'),
            ]);

            $row = self::logSms($from, $to, $body, (string) ($message->status ?? 'queued'), $message->sid ?? null);

            return [
                'success' => true,
                'message' => 'SMS sent successfully',
                'sid' => $message->sid ?? null,
                'status' => $message->status ?? 'queued',
                'from' => $from,
                'to' => $to,
                'sms_id' => $row?->id,
            ];
        } catch (\Throwable $e) {
            Log::error('SMS send failed: '.$e->getMessage(), [
                'to' => $to,
                'from' => $from,
            ]);
            self::logSms($from, $to, $body, 'failed');

            return ['success' => false, 'error' => 'Failed to send SMS: '.$e->getMessage()];
        }
    }

    function startCallFromConversation($targetNumber, $conversationId, $from = null){

        //$conversation = Conversation::find($conversationId);
      
       
        //log the request
        Log::info('[Twilio]: startCallFromConversation', [
            'conversationId' => $conversationId,
            'targetNumber' => $targetNumber,
        ]);

        


        try {
            $client = new TwilioClient($this->sid, $this->token);

            $fromNumber = self::formatPhoneNumber($from) ?: PhoneNumber::twilioCallerId() ?: $this->twilioNumber;
            Log::info("[Twilio][startCallFromConversation][Starting call to $targetNumber from $fromNumber] ", [
                'conversationId' => $conversationId,
                'targetNumber' => $targetNumber,
                'twilioNumber' => $fromNumber
            ]);

            $call = $client->calls->create(
                $targetNumber,
                $fromNumber,
                ["url" => config('app.url')."/api/bare/call/conversation/{$conversationId}/handle"]
            );

            Log::info("Call started successfully!", [
                'call' => $call,
                'conversationId' => $conversationId
            ]);

            return $call;
        } catch (\Exception $e) {
            Log::error("Failed to start call: " . $e->getMessage());
            return false;
        }




    }

    /**
     * Start a phone call using Twilio
     * 
     * @param string $targetNumber The phone number to call
     * @param string $room The room name for the call
     * @param string|null $sid Optional Twilio SID
     * @param string|null $token Optional Twilio token
     * @param string|null $twilioNumber Optional Twilio phone number
     * @return \Twilio\Rest\Api\V2010\Account\CallInstance|false
     */
    function startCall($targetNumber = null, $room = null, $sid = null, $token = null, $twilioNumber = null)
    {
        $sid = $sid ?? $this->sid;
        $token = $token ?? $this->token;
        $twilioNumber = $twilioNumber ?? $this->twilioNumber;
        $targetNumber = $targetNumber ?? $this->targetNumber;
        $room = $room ?? uniqid('call_');

        
        //log the request
        Log::info('[ConversationPathCallController]: startCall', [
            'conversationPathId' => $conversationPathId,
            'request' => $validated
        ]);

        

        $path_state = ['twilio_incoming_call'=>$validated];

        try {
            $client = new TwilioClient($sid, $token);

            Log::info("Starting call to $targetNumber from $twilioNumber in room $room");

            $call = $client->calls->create(
                $targetNumber,
                $twilioNumber,
                ["url" => config('app.url').'/api/conversation-path-call/continue/{conversationId}']
            );

            Log::info("Call started successfully!", [
                'call_sid' => $call->sid,
                'room' => $room
            ]);

            return $call;
        } catch (\Exception $e) {
            Log::error("Failed to start call: " . $e->getMessage());
            return false;
        }
    }

    private static function logSms(?string $from, ?string $to, string $body, string $status, ?string $sid = null): ?SmsMessage
    {
        if (! $from || ! $to) {
            return null;
        }
        try {
            return SmsMessage::create([
                'user_id' => auth()->id(),
                'from_number' => $from,
                'to_number' => $to,
                'body' => $body,
                'direction' => 'outgoing',
                'status' => $status,
                'twilio_sid' => $sid,
            ]);
        } catch (\Throwable $e) {
            Log::error('SMS log failed: '.$e->getMessage());

            return null;
        }
    }
}
