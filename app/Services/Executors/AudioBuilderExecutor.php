<?php

namespace App\Services\Executors;

use App\Models\AudioFile;
use Exception;

class AudioBuilderExecutor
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

    public function audio_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = AudioFile::query()->orderByDesc('id');
        if (! $this->admin()) {
            $query->where('user_id', $this->user->id);
        }
        if (! empty($arguments['type'])) {
            $query->where('type', $arguments['type']);
        }
        $rows = $query->limit(80)->get()->map(fn (AudioFile $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function audio_get($arguments)
    {
        $row = $this->findOwned($arguments['audio_file_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Audio file not found'];
        }

        return ['success' => true, 'data' => $this->present($row, true)];
    }

    public function audio_delete($arguments)
    {
        $row = $this->findOwned($arguments['audio_file_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Audio file not found'];
        }
        try {
            $row->delete();

            return ['success' => true, 'data' => ['id' => $row->id, 'deleted' => true]];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'audio_list',
                'description' => 'List audio files',
                'strict' => true,
                'parameters' => [
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'general, phone-tree, user, system, memo, stream'],
                ],
            ],
            [
                'name' => 'audio_get',
                'description' => 'Get one audio file',
                'strict' => true,
                'parameters' => [
                    ['name' => 'audio_file_id', 'type' => 'integer', 'required' => true, 'description' => 'Audio file id'],
                ],
            ],
            [
                'name' => 'audio_delete',
                'description' => 'Delete an audio file',
                'strict' => true,
                'parameters' => [
                    ['name' => 'audio_file_id', 'type' => 'integer', 'required' => true, 'description' => 'Audio file id'],
                ],
            ],
        ];
    }

    private function admin(): bool
    {
        return $this->user && method_exists($this->user, 'isAdmin') && $this->user->isAdmin();
    }

    private function findOwned($id): ?AudioFile
    {
        if (! $id || ! $this->user) {
            return null;
        }
        $query = AudioFile::query();
        if (! $this->admin()) {
            $query->where('user_id', $this->user->id);
        }

        return $query->find($id);
    }

    private function present(AudioFile $row, bool $detail = false): array
    {
        $data = [
            'id' => $row->id,
            'name' => $row->name,
            'type' => $row->type,
            'source_type' => $row->source_type,
            'file_type' => $row->file_type,
            'file_size' => $row->file_size,
            'is_active' => (bool) $row->is_active,
            'url' => url('api/audio-files/'.$row->id.'/serve'),
        ];
        if ($detail) {
            $data['description'] = $row->description;
            $data['context'] = $row->context;
        }

        return $data;
    }
}
