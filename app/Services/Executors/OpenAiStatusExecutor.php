<?php

namespace App\Services\Executors;

use App\Http\Controllers\AdminStatusController;
use Exception;

class OpenAiStatusExecutor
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

    public function openai_status($arguments)
    {
        if (! $this->admin()) {
            return ['success' => false, 'error' => 'Admin required'];
        }
        try {
            $status = app(AdminStatusController::class)->openai()->getData(true);

            return ['success' => true, 'data' => $status];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'openai_status',
                'description' => 'Show whether the OpenAI key is configured and whether the API responds. Does not reveal the key.',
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
