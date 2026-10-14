<?php

namespace App\Services\Executors;

use App\Models\Document;
use App\Services\Tools\CatalogAccess;
use Exception;

class DocumentBuilderExecutor
{
    private $user;

    public function __construct($user = null)
    {
        $this->user = $user;
    }

    public function setConversation($conversation)
    {
    }

    public function document_list($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $query = Document::query()->with('tool:id,name')->orderByDesc('id');
        if (! CatalogAccess::isCatalogAdmin($this->user)) {
            $query->where('user_id', $this->user->id);
        }
        $rows = $query->limit(80)->get()->map(fn (Document $row) => $row->present());

        return ['success' => true, 'data' => $rows];
    }

    public function document_get($arguments)
    {
        $row = $this->findOwned($arguments['document_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Document not found'];
        }

        return ['success' => true, 'data' => $row->present(true)];
    }

    public function document_create($arguments)
    {
        if (! $this->user) {
            return ['success' => false, 'error' => 'User is required'];
        }
        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name === '') {
            return ['success' => false, 'error' => 'Name is required'];
        }
        $toolId = (int) ($arguments['tool_id'] ?? 0);
        $body = (string) ($arguments['body'] ?? '');
        $row = new Document([
            'user_id' => $this->user->id,
            'name' => $name,
            'description' => $arguments['description'] ?? null,
            'is_active' => true,
        ]);
        if ($toolId) {
            if (! CatalogAccess::mayAttachTool($this->user, $toolId)) {
                return ['success' => false, 'error' => 'That tool is not available'];
            }
            $row->source = Document::SOURCE_TOOL;
            $row->tool_id = $toolId;
            $row->mime = 'application/json';
            $row->save();
        } elseif ($body !== '') {
            $slug = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $name) ?: 'note';
            $path = 'documents/'.$slug.'-'.uniqid('', true).'.txt';
            \Illuminate\Support\Facades\Storage::disk('public')->put($path, $body);
            $row->source = Document::SOURCE_UPLOAD;
            $row->file_path = $path;
            $row->original_name = $slug.'.txt';
            $row->mime = 'text/plain';
            $row->file_size = strlen($body);
            $row->extracted_text = $body;
            $row->save();
        } else {
            return ['success' => false, 'error' => 'Paste text or pick a tool_id for a live tool document'];
        }

        return ['success' => true, 'data' => $row->load('tool:id,name')->present(true)];
    }

    public function document_update($arguments)
    {
        $row = $this->findOwned($arguments['document_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Document not found'];
        }
        if ($row->source === Document::SOURCE_TOOL) {
            return ['success' => false, 'error' => 'This document reads a live tool. Change the tool on the page instead of editing text.'];
        }
        $payload = [];
        foreach (['name', 'description'] as $field) {
            if (array_key_exists($field, $arguments) && trim((string) $arguments[$field]) !== '') {
                $payload[$field] = trim((string) $arguments[$field]);
            }
        }
        $append = trim((string) ($arguments['append'] ?? ''));
        $body = array_key_exists('body', $arguments) ? (string) $arguments['body'] : null;
        if ($append !== '') {
            $current = (string) ($row->extracted_text ?? '');
            $body = $current === '' ? $append : $current."\n".$append;
        }
        if ($body !== null) {
            $path = $row->file_path;
            if (! $path) {
                $slug = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $row->name) ?: 'note';
                $path = 'documents/'.$slug.'-'.uniqid('', true).'.txt';
                $payload['file_path'] = $path;
                $payload['original_name'] = $slug.'.txt';
                $payload['mime'] = 'text/plain';
                $payload['source'] = Document::SOURCE_UPLOAD;
            }
            \Illuminate\Support\Facades\Storage::disk('public')->put($path, $body);
            $payload['extracted_text'] = $body;
            $payload['file_size'] = strlen($body);
        }
        if (! $payload) {
            return ['success' => false, 'error' => 'Nothing to update. Pass body, append, name, or description.'];
        }
        $row->update($payload);

        return ['success' => true, 'data' => $row->fresh(['tool:id,name'])->present(true)];
    }

    public function document_delete($arguments)
    {
        $row = $this->findOwned($arguments['document_id'] ?? null);
        if (! $row) {
            return ['success' => false, 'error' => 'Document not found'];
        }
        try {
            if ($row->file_path) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($row->file_path);
            }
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
                'name' => 'document_list',
                'description' => 'List uploaded documents and live tool documents',
                'strict' => true,
                'parameters' => [],
            ],
            [
                'name' => 'document_get',
                'description' => 'Get one document, including extracted text',
                'strict' => true,
                'parameters' => [
                    ['name' => 'document_id', 'type' => 'integer', 'required' => true, 'description' => 'Document id'],
                ],
            ],
            [
                'name' => 'document_create',
                'description' => 'Create a text document or a live tool document. File uploads stay on the page.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'name', 'type' => 'string', 'required' => true, 'description' => 'Document name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'What this is for'],
                    ['name' => 'body', 'type' => 'string', 'required' => false, 'description' => 'Plain text to store'],
                    ['name' => 'tool_id', 'type' => 'integer', 'required' => false, 'description' => 'Tool to run each time this document is read'],
                ],
            ],
            [
                'name' => 'document_update',
                'description' => 'Change a text document. Use append to add a line. Do not create a second document to edit one that already exists.',
                'strict' => true,
                'parameters' => [
                    ['name' => 'document_id', 'type' => 'integer', 'required' => true, 'description' => 'Document id'],
                    ['name' => 'body', 'type' => 'string', 'required' => false, 'description' => 'Replace the whole text'],
                    ['name' => 'append', 'type' => 'string', 'required' => false, 'description' => 'Add this line to the end'],
                    ['name' => 'name', 'type' => 'string', 'required' => false, 'description' => 'New name'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'description' => 'New description'],
                ],
            ],
            [
                'name' => 'document_delete',
                'description' => 'Delete a document',
                'strict' => true,
                'parameters' => [
                    ['name' => 'document_id', 'type' => 'integer', 'required' => true, 'description' => 'Document id'],
                ],
            ],
        ];
    }

    private function findOwned($id): ?Document
    {
        if (! $id || ! $this->user) {
            return null;
        }
        $query = Document::query()->with('tool:id,name')->where('id', $id);
        if (! CatalogAccess::isCatalogAdmin($this->user)) {
            $query->where('user_id', $this->user->id);
        }

        return $query->first();
    }
}
