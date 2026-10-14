<?php

namespace App\Services\Executors;

use App\Models\PageNote;
use Exception;
use Illuminate\Support\Facades\Validator;

class PageNoteBuilderExecutor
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

    public function page_note_list($arguments)
    {
        $query = PageNote::query()->orderByDesc('id');
        if (! empty($arguments['status'])) {
            $query->where('status', $arguments['status']);
        }
        if (! empty($arguments['type'])) {
            $query->where('type', $arguments['type']);
        }
        $rows = $query->limit(80)->get()->map(fn (PageNote $row) => $this->present($row));

        return ['success' => true, 'data' => $rows];
    }

    public function page_note_get($arguments)
    {
        $row = PageNote::query()->find($arguments['page_note_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Page note not found'];
        }

        return ['success' => true, 'data' => $this->present($row)];
    }

    public function page_note_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $validator = Validator::make($arguments, [
            'title' => 'required|string|max:255',
            'body' => 'nullable|string',
            'type' => 'nullable|in:feature,bug,todo,design,note,issue',
            'page_path' => 'nullable|string|max:500',
        ]);
        if ($validator->fails()) {
            return ['success' => false, 'error' => $validator->errors()->all()];
        }
        $type = $arguments['type'] ?? 'note';
        if ($type === 'issue') {
            $type = 'bug';
        }
        try {
            $row = PageNote::create([
                'user_id' => $this->user->id,
                'title' => $arguments['title'],
                'body' => $arguments['body'] ?? null,
                'type' => $type,
                'page_path' => $arguments['page_path'] ?? null,
                'status' => 'open',
            ]);

            return ['success' => true, 'data' => $this->present($row)];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function page_note_update($arguments)
    {
        $row = PageNote::query()->find($arguments['page_note_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Page note not found'];
        }
        $payload = [];
        foreach (['title', 'body', 'type', 'status'] as $field) {
            if (array_key_exists($field, $arguments) && $arguments[$field] !== '') {
                $payload[$field] = $arguments[$field] === 'issue' && $field === 'type' ? 'bug' : $arguments[$field];
            }
        }
        if ($payload) {
            $row->update($payload);
        }

        return ['success' => true, 'data' => $this->present($row->fresh())];
    }

    public function getMethodSchema()
    {
        return [
            [
                'name' => 'page_note_list',
                'description' => 'List page notes (bugs, todos, features)',
                'strict' => true,
                'parameters' => [
                    ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => 'open, done, or dismissed'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'feature, bug, todo, design, note'],
                ],
            ],
            [
                'name' => 'page_note_get',
                'description' => 'Get one page note',
                'strict' => true,
                'parameters' => [
                    ['name' => 'page_note_id', 'type' => 'integer', 'required' => true, 'description' => 'Page note id'],
                ],
            ],
            [
                'name' => 'page_note_create',
                'description' => 'Create a page note. After create, the app opens it.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'title', 'type' => 'string', 'required' => true, 'description' => 'Title'],
                    ['name' => 'body', 'type' => 'string', 'required' => false, 'description' => 'Details'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'feature, bug, todo, design, note'],
                    ['name' => 'page_path', 'type' => 'string', 'required' => false, 'description' => 'App path this note is about'],
                ],
            ],
            [
                'name' => 'page_note_update',
                'description' => 'Update a page note status or text',
                'strict' => true,
                'parameters' => [
                    ['name' => 'page_note_id', 'type' => 'integer', 'required' => true, 'description' => 'Page note id'],
                    ['name' => 'title', 'type' => 'string', 'required' => false, 'description' => 'Title'],
                    ['name' => 'body', 'type' => 'string', 'required' => false, 'description' => 'Details'],
                    ['name' => 'type', 'type' => 'string', 'required' => false, 'description' => 'Type'],
                    ['name' => 'status', 'type' => 'string', 'required' => false, 'description' => 'open, done, or dismissed'],
                ],
            ],
        ];
    }

    private function present(PageNote $row): array
    {
        return [
            'id' => $row->id,
            'title' => $row->title,
            'body' => $row->body,
            'type' => $row->type,
            'status' => $row->status,
            'page_path' => $row->page_path,
        ];
    }
}
