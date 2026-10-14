<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\ContactList;
use App\Services\ContactDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactListController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = ContactDirectory::ownedLists($request->user())
            ->map(fn (ContactList $row) => ContactDirectory::presentList($row));

        return response()->json($rows->values());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'contact_ids' => 'nullable|array',
            'contact_ids.*' => 'integer',
        ]);

        $existing = ContactList::query()
            ->where('user_id', $request->user()->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
            ->first();
        if ($existing) {
            return response()->json([
                'message' => 'A group with that name already exists.',
                'errors' => ['name' => ['A group with that name already exists.']],
            ], 422);
        }

        $list = ContactList::create([
            'user_id' => $request->user()->id,
            'name' => trim($validated['name']),
            'description' => $validated['description'] ?? null,
        ]);
        $ids = ContactDirectory::parseIds($validated['contact_ids'] ?? []);
        if ($ids) {
            $list->contacts()->sync($ids);
        }

        return response()->json(ContactDirectory::presentList($list->fresh(), true), 201);
    }

    public function show(Request $request, ContactList $contactList): JsonResponse
    {
        $this->ensureOwner($request, $contactList);

        return response()->json(ContactDirectory::presentList($contactList, true));
    }

    public function update(Request $request, ContactList $contactList): JsonResponse
    {
        $this->ensureOwner($request, $contactList);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'contact_ids' => 'nullable|array',
            'contact_ids.*' => 'integer',
        ]);

        $clash = ContactList::query()
            ->where('user_id', $request->user()->id)
            ->where('id', '!=', $contactList->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
            ->exists();
        if ($clash) {
            return response()->json([
                'message' => 'A group with that name already exists.',
                'errors' => ['name' => ['A group with that name already exists.']],
            ], 422);
        }

        $contactList->update([
            'name' => trim($validated['name']),
            'description' => $validated['description'] ?? $contactList->description,
        ]);
        if (array_key_exists('contact_ids', $validated)) {
            $contactList->contacts()->sync(ContactDirectory::parseIds($validated['contact_ids']));
        }

        return response()->json(ContactDirectory::presentList($contactList->fresh(), true));
    }

    public function destroy(Request $request, ContactList $contactList): JsonResponse
    {
        $this->ensureOwner($request, $contactList);
        $contactList->delete();

        return response()->json(null, 200);
    }

    public function addMember(Request $request, ContactList $contactList): JsonResponse
    {
        $this->ensureOwner($request, $contactList);
        $validated = $request->validate([
            'contact_id' => 'required|integer|exists:contacts,id',
        ]);
        $contact = Contact::query()->findOrFail($validated['contact_id']);
        $this->authorize('view', $contact);
        $contactList->contacts()->syncWithoutDetaching([$contact->id]);

        return response()->json(ContactDirectory::presentList($contactList->fresh(), true));
    }

    public function removeMember(Request $request, ContactList $contactList, Contact $contact): JsonResponse
    {
        $this->ensureOwner($request, $contactList);
        $contactList->contacts()->detach($contact->id);

        return response()->json(ContactDirectory::presentList($contactList->fresh(), true));
    }

    private function ensureOwner(Request $request, ContactList $contactList): void
    {
        if ((int) $contactList->user_id !== (int) $request->user()->id) {
            abort(403, 'That group belongs to another user.');
        }
    }
}
