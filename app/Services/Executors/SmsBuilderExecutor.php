<?php

namespace App\Services\Executors;

use App\Models\SmsMessage;
use App\Services\Tools\CatalogAccess;
use App\Services\Twilio;
use Exception;
use Illuminate\Support\Facades\Validator;

class SmsBuilderExecutor
{
    private $user;
    private $conversation;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function sms_list($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $rows = SmsMessage::query()->orderByDesc('id')->limit(40)->get()->map(fn (SmsMessage $row) => [
            'id' => $row->id,
            'from_number' => $row->from_number,
            'to_number' => $row->to_number,
            'body' => $row->body,
            'direction' => $row->direction,
            'status' => $row->status,
            'created_at' => optional($row->created_at)->toIso8601String(),
        ]);

        return ['success' => true, 'data' => $rows];
    }

    public function sms_send_admin($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        $validator = Validator::make($arguments, [
            'to' => 'required|string|max:20',
            'body' => 'required|string|max:1600',
            'from' => 'nullable|string|max:20',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $result = Twilio::sendSms($arguments['to'], $arguments['body'], $arguments['from'] ?? null);
            if (! ($result['success'] ?? false)) {
                return ['success' => false, 'error' => $result['error'] ?? 'Failed to send SMS'];
            }
            return [
                'success' => true,
                'data' => [
                    'id' => $result['sms_id'] ?? null,
                    'to_number' => $result['to'] ?? $arguments['to'],
                    'status' => $result['status'] ?? 'queued',
                    'sid' => $result['sid'] ?? null,
                ],
            ];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'sms_list',
                'description' => 'List recent SMS messages',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'sms_send_admin',
                'description' => 'Send an SMS from the admin SMS page. Only send when the user clearly asks to send a message.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'to', 'type' => 'string', 'required' => true, 'description' => 'Destination phone number'],
                    ['name' => 'body', 'type' => 'string', 'required' => true, 'description' => 'Message body'],
                    ['name' => 'from', 'type' => 'string', 'required' => false, 'description' => 'From number override'],
                ],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && (CatalogAccess::isCatalogAdmin($this->user) || (method_exists($this->user, 'isAdmin') && $this->user->isAdmin()));
    }
}
