<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\DocumentText;
use App\Services\Tools\CatalogAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Document::query()->with(['tool:id,name', 'user:id,name,email'])->orderByDesc('id');
        if ($request->boolean('all')) {
            if (! CatalogAccess::isCatalogAdmin($request->user())) {
                abort(403, 'Admin required');
            }
        } else {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json([
            'documents' => $query->limit(300)->get()->map(fn (Document $row) => $row->present())->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'source' => 'nullable|in:upload,tool',
            'tool_id' => 'nullable|integer|exists:tools,id',
            'body' => 'nullable|string',
            'file' => 'nullable|file|max:10240',
        ]);
        $source = $validated['source'] ?? ($request->hasFile('file') || filled($validated['body'] ?? null) ? 'upload' : 'tool');
        $row = new Document([
            'user_id' => $request->user()->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'source' => $source,
            'is_active' => true,
        ]);

        if ($source === 'tool') {
            $toolId = (int) ($validated['tool_id'] ?? 0);
            if (! $toolId || ! CatalogAccess::mayAttachTool($request->user(), $toolId)) {
                throw ValidationException::withMessages(['tool_id' => 'Pick a tool you can use.']);
            }
            $row->tool_id = $toolId;
            $row->mime = 'application/json';
            $row->save();

            return response()->json($row->load('tool:id,name')->present(true), 201);
        }

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $this->assertAllowedFile($file->getClientOriginalName(), (string) $file->getMimeType());
            $path = $file->store('documents', 'public');
            $row->file_path = $path;
            $row->original_name = $file->getClientOriginalName();
            $row->mime = $file->getMimeType();
            $row->file_size = $file->getSize();
            $full = Storage::disk('public')->path($path);
            $row->extracted_text = DocumentText::extract($full, (string) $row->mime, (string) $row->original_name);
        } elseif (filled($validated['body'] ?? null)) {
            $name = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $validated['name']) ?: 'note';
            $path = 'documents/'.$name.'-'.uniqid('', true).'.txt';
            Storage::disk('public')->put($path, $validated['body']);
            $row->file_path = $path;
            $row->original_name = $name.'.txt';
            $row->mime = 'text/plain';
            $row->file_size = strlen($validated['body']);
            $row->extracted_text = $validated['body'];
        } else {
            throw ValidationException::withMessages(['file' => 'Upload a file or paste text.']);
        }
        $row->save();

        return response()->json($row->present(true), 201);
    }

    public function show(Request $request, Document $document): JsonResponse
    {
        $this->assertView($request, $document);

        return response()->json($document->load(['tool:id,name', 'user:id,name,email'])->present(true));
    }

    public function update(Request $request, Document $document): JsonResponse
    {
        $this->assertManage($request, $document);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'is_active' => 'nullable|boolean',
            'tool_id' => 'nullable|integer|exists:tools,id',
        ]);
        if (array_key_exists('tool_id', $validated) && $document->source === 'tool') {
            $toolId = (int) $validated['tool_id'];
            if (! $toolId || ! CatalogAccess::mayAttachTool($request->user(), $toolId)) {
                throw ValidationException::withMessages(['tool_id' => 'Pick a tool you can use.']);
            }
            $document->tool_id = $toolId;
        }
        $document->fill(collect($validated)->except('tool_id')->all());
        $document->save();

        return response()->json($document->load(['tool:id,name', 'user:id,name,email'])->present(true));
    }

    public function destroy(Request $request, Document $document): JsonResponse
    {
        $this->assertManage($request, $document);
        if ($document->file_path) {
            Storage::disk('public')->delete($document->file_path);
        }
        $document->delete();

        return response()->json(['deleted' => true, 'id' => $document->id]);
    }

    public function serve(Request $request, Document $document): StreamedResponse|JsonResponse
    {
        $this->assertView($request, $document);
        $path = $document->storagePath();
        if (! $path) {
            return response()->json(['message' => 'No file on this document.'], 404);
        }

        return response()->download($path, $document->original_name ?: $document->name);
    }

    private function assertView(Request $request, Document $document): void
    {
        if (CatalogAccess::isCatalogAdmin($request->user())) {
            return;
        }
        if ((int) $document->user_id !== (int) $request->user()->id) {
            abort(403, 'You cannot view this document.');
        }
    }

    private function assertManage(Request $request, Document $document): void
    {
        $this->assertView($request, $document);
    }

    private function assertAllowedFile(string $name, string $mime): void
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $ok = [
            'pdf', 'txt', 'md', 'csv', 'json', 'xml', 'html', 'htm', 'log', 'docx',
        ];
        if (! in_array($ext, $ok, true)) {
            throw ValidationException::withMessages(['file' => 'Use PDF, Word (.docx), or a text file.']);
        }
    }
}
