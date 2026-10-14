<?php

namespace App\Services\Executors;

use App\Services\DisplayService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class DisplayExecutor
{
    private $user;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function update_display($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'A signed-in user is required to update a display.'];
        }
        $validator = Validator::make($arguments, [
            'html_content' => 'required|string',
            'display_name' => 'nullable|string|max:80',
            'audio_url' => 'nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $service = app(DisplayService::class);
            $display = $service->upsertForUser($this->user, $arguments);

            return [
                'success' => true,
                'message' => 'Display "'.$display->name.'" updated. It is live on the Displays page and the kiosk link.',
                'data' => $service->present($display, true),
            ];
        } catch (\Throwable $e) {
            Log::error('[DisplayExecutor] update_display', ['error' => $e->getMessage()]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function get_display($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'A signed-in user is required.'];
        }
        $service = app(DisplayService::class);
        $name = $arguments['display_name'] ?? $arguments['name'] ?? 'main';
        $display = $service->findForUser($this->user, $name);
        if (! $display) {
            return ['success' => false, 'error' => 'No display named '.$name.' yet. Call update_display first.'];
        }

        return ['success' => true, 'data' => $service->present($display, true)];
    }

    public function list_displays($arguments = [])
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'A signed-in user is required.'];
        }

        return [
            'success' => true,
            'data' => app(DisplayService::class)->listForUser($this->user)->values()->all(),
        ];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'update_display',
                'description' => 'Push live HTML onto this user\'s display screen. Use for scoreboards, checklists, posters, dashboards, forms, or any visual the user should see on a TV, tablet, or the Displays page. Keep HTML self-contained with inline CSS. Do not put the HTML in the chat reply.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'html_content', 'type' => 'string', 'required' => true, 'description' => 'Self-contained HTML fragment or document. Inline CSS. No external scripts. Under 50 KB. Large type, high contrast, good on a TV.'],
                    ['name' => 'display_name', 'type' => 'string', 'required' => false, 'description' => 'Short name for this screen. Default main. Use a new name only if they asked for a second screen.'],
                    ['name' => 'audio_url', 'type' => 'string', 'required' => false, 'description' => 'Optional URL of a short audio clip to play when this content appears.'],
                ],
            ],
            [
                'name' => 'get_display',
                'description' => 'Read the current HTML on one of this user\'s displays.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'display_name', 'type' => 'string', 'required' => false, 'description' => 'Display name. Default main.'],
                ],
            ],
            [
                'name' => 'list_displays',
                'description' => 'List this user\'s live HTML displays.',
                'strict' => true,
                'parameters' => [],
            ],
        ];
    }
}
