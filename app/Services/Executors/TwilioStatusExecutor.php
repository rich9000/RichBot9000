<?php

namespace App\Services\Executors;

use App\Http\Controllers\AdminStatusController;
use Exception;

class TwilioStatusExecutor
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

    public function twilio_status($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        try {
            $status = app(AdminStatusController::class)->twilio()->getData(true);

            return ['success' => true, 'data' => $status];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'twilio_status',
                'description' => 'Show Twilio account configuration, balance, numbers, and webhook URLs. Does not send SMS or start calls.',
                'strict' => true,
                'parameters' => [],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin();
    }
}
