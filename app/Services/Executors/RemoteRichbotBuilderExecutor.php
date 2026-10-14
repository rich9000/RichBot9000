<?php

namespace App\Services\Executors;

use App\Models\AudioFile;
use App\Models\RemoteRichbot;
use App\Models\Assistant;
use App\Services\AdminCaller;
use App\Services\RemoteRichbotAccess;
use App\Services\RemoteRichbotSenses;
use App\Services\Tools\CatalogAccess;
use Exception;
use Illuminate\Support\Facades\Validator;

class RemoteRichbotBuilderExecutor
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

    public function remote_richbot_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = RemoteRichbot::query()->orderByDesc('last_seen');
        if (! app(RemoteRichbotAccess::class)->isDeviceAdmin($this->user)) {
            $query->where('user_id', $this->user->id);
        }
        $rows = $query->get()->map(fn (RemoteRichbot $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function remote_richbot_get($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function remote_richbot_command($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }
        $validator = Validator::make($arguments, [
            'command' => 'required|string|max:255',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        try {
            $cmd = $row->commands()->create([
                'command' => $arguments['command'],
                'parameters' => $arguments['parameters'] ?? null,
                'user_id' => $this->user->id,
                'richbot_id' => $row->id,
            ]);

            return ['success' => true, 'data' => ['id' => $cmd->id, 'command' => $cmd->command, 'remote_richbot_id' => $row->id]];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function remote_richbot_attach($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }
        $assistantId = $arguments['assistant_id'] ?? null;
        if ($assistantId) {
            $assistant = Assistant::query()->find($assistantId);
            if (! $assistant
                || app(AdminCaller::class)->isAdminAssistant((int) $assistant->id)
                || ! CatalogAccess::mayUseAssistant($this->user, $assistant)) {
                return ['success' => false, 'error' => 'You are not allowed to use this assistant.'];
            }
        }
        $row->assistant_id = $assistantId ?: null;
        $row->save();
        $row->commands()->create([
            'command' => $assistantId ? 'attach_assistant' : 'detach_assistant',
            'parameters' => ['assistant_id' => $assistantId],
            'user_id' => $this->user->id,
            'richbot_id' => $row->id,
        ]);

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function remote_richbot_play($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }
        $fileId = $arguments['audio_file_id'] ?? null;
        if (! $fileId) {
            return ['success' => false, 'error' => 'audio_file_id is required'];
        }
        $file = AudioFile::find($fileId);
        if (! $file) {
            return ['success' => false, 'error' => 'Audio file not found'];
        }
        $url = url('api/audio-files/'.$file->id.'/serve');
        $cmd = $row->commands()->create([
            'command' => 'play_url',
            'parameters' => ['url' => $url, 'audio_file_id' => $file->id],
            'user_id' => $this->user->id,
            'richbot_id' => $row->id,
        ]);

        return ['success' => true, 'data' => ['id' => $cmd->id, 'url' => $url, 'name' => $file->name]];
    }

    public function remote_richbot_keyword_add($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }
        $word = trim((string) ($arguments['word'] ?? $arguments['prompt'] ?? ''));
        $target = $arguments['target_type'] ?? (($arguments['assistant_id'] ?? null) ? 'assistant' : 'tool');
        $tool = trim((string) ($arguments['tool'] ?? $arguments['action'] ?? ''));
        if ($word === '') {
            return ['success' => false, 'error' => 'word is required'];
        }
        if ($target === 'assistant') {
            $tool = $arguments['assistant_id'] ? (string) $arguments['assistant_id'] : 'attached';
        } elseif ($tool === '') {
            return ['success' => false, 'error' => 'tool is required'];
        }
        $trigger = $row->mediaTriggers()->create([
            'type' => 'audio_keyword',
            'prompt' => $word,
            'match_mode' => $arguments['match_mode'] ?? 'contains_word',
            'target_type' => $target === 'assistant' ? 'assistant' : 'tool',
            'action' => $tool,
            'details' => $arguments['note'] ?? $arguments['details'] ?? null,
        ]);

        return ['success' => true, 'data' => $trigger];
    }

    /**
     * Take a picture through the device camera and answer a question about it.
     */
    public function remote_richbot_look($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }

        return app(RemoteRichbotSenses::class)->look($row, $this->user, (string) ($arguments['question'] ?? ''));
    }

    /**
     * What the device heard recently.
     */
    public function remote_richbot_listen($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }

        return app(RemoteRichbotSenses::class)->listen($row, (int) ($arguments['minutes'] ?? 5));
    }

    /**
     * Speak text out loud on the device.
     */
    public function remote_richbot_say($arguments)
    {
        $row = $this->findVisible($arguments['remote_richbot_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Remote Richbot not found'];
        }

        return app(RemoteRichbotSenses::class)->say($row, $this->user, (string) ($arguments['text'] ?? ''));
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'remote_richbot_list',
                'description' => 'List remote Richbot devices for this account',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'remote_richbot_get',
                'description' => 'Get one remote Richbot',
                'strict' => true,
                'parameters' => [
                    ['name' => 'remote_richbot_id', 'type' => 'integer', 'required' => true, 'description' => 'Remote Richbot id'],
                ],
            ],
            [
                'name' => 'remote_richbot_command',
                'description' => 'Queue a command for a remote Richbot device',
                'strict' => true,
                'parameters' => [
                    ['name' => 'remote_richbot_id', 'type' => 'integer', 'required' => true, 'description' => 'Remote Richbot id'],
                    ['name' => 'command', 'type' => 'string', 'required' => true, 'description' => 'Command name'],
                ],
            ],
            [
                'name' => 'remote_richbot_attach',
                'description' => 'Attach or detach an assistant on a remote Richbot',
                'strict' => true,
                'parameters' => [
                    ['name' => 'remote_richbot_id', 'type' => 'integer', 'required' => true, 'description' => 'Remote Richbot id'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant id, empty to detach'],
                ],
            ],
            [
                'name' => 'remote_richbot_play',
                'description' => 'Play an audio library clip on a remote Richbot speaker',
                'strict' => true,
                'parameters' => [
                    ['name' => 'remote_richbot_id', 'type' => 'integer', 'required' => true, 'description' => 'Remote Richbot id'],
                    ['name' => 'audio_file_id', 'type' => 'integer', 'required' => true, 'description' => 'Audio file id'],
                ],
            ],
            [
                'name' => 'remote_richbot_keyword_add',
                'description' => 'Add a spoken keyword that runs a tool or sends the rest of the sentence to an assistant',
                'strict' => true,
                'parameters' => [
                    ['name' => 'remote_richbot_id', 'type' => 'integer', 'required' => true, 'description' => 'Remote Richbot id'],
                    ['name' => 'word', 'type' => 'string', 'required' => true, 'description' => 'Word or phrase to match'],
                    ['name' => 'tool', 'type' => 'string', 'required' => false, 'description' => 'Tool method name when target is a tool'],
                    ['name' => 'target_type', 'type' => 'string', 'required' => false, 'description' => 'tool or assistant'],
                    ['name' => 'match_mode', 'type' => 'string', 'required' => false, 'description' => 'contains_word, starts_with, exact, or contains'],
                    ['name' => 'assistant_id', 'type' => 'integer', 'required' => false, 'description' => 'Assistant to receive the remainder, or omit for the attached assistant'],
                ],
            ],
        ];
    }

    private function findVisible($id): ?RemoteRichbot
    {
        if (! $id || ! $this->user) {
            return null;
        }
        $access = app(RemoteRichbotAccess::class);
        $row = is_numeric($id) ? RemoteRichbot::query()->find((int) $id) : null;
        if (! $row && is_string($id)) {
            // Allow "Front door" or the device uuid as well as the numeric id.
            $row = RemoteRichbot::query()->where('remote_richbot_id', $id)->first()
                ?? RemoteRichbot::query()->where('name', $id)->get()->first(fn ($device) => $access->canUse($this->user, $device));
        }

        return $row && $access->canUse($this->user, $row) ? $row : null;
    }

    private function present(RemoteRichbot $row, bool $full = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'status' => $row->status,
            'location' => $row->location,
            'last_seen' => optional($row->last_seen)->toIso8601String(),
        ];
        if ($full) {
            $data['remote_richbot_id'] = $row->remote_richbot_id;
        }

        return $data;
    }
}
