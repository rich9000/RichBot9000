<?php

namespace App\Services\Executors;

use App\Services\AdminCaller;

class AdminCallerExecutor
{
    private $conversation;

    public function setConversation($conversation)
    {
        $this->conversation = $conversation;
    }

    public function verify_admin_caller($arguments)
    {
        return app(AdminCaller::class)->verify($this->conversation);
    }

    public function switch_admin_mode($arguments)
    {
        $mode = is_array($arguments) ? (string) ($arguments['mode'] ?? '') : '';

        return app(AdminCaller::class)->switchMode($this->conversation, $mode);
    }

    public function admin_callback($arguments)
    {
        $reason = is_array($arguments) ? (string) ($arguments['reason'] ?? '') : '';

        return app(AdminCaller::class)->requestCallback($this->conversation, $reason);
    }
}
