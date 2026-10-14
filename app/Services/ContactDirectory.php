<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\ContactList;
use App\Models\User;
use Illuminate\Support\Collection;

class ContactDirectory
{
    public static function present(Contact $contact, User $user): array
    {
        $contact->loadMissing([
            'contactGroups' => function ($query) use ($user) {
                $query->where('groupable_type', User::class)
                    ->where('groupable_id', $user->id);
            },
            'lists' => function ($query) use ($user) {
                $query->where('contact_lists.user_id', $user->id)->orderBy('name');
            },
        ]);

        $groups = $contact->lists->map(fn (ContactList $group) => [
            'id' => $group->id,
            'name' => $group->name,
        ])->values();

        return [
            'id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'type' => $contact->type,
            'opt_in_at' => $contact->opt_in_at,
            'user_id' => $contact->user_id,
            'created_at' => $contact->created_at,
            'updated_at' => $contact->updated_at,
            'contactGroups' => $contact->contactGroups->values(),
            'groups' => $groups,
            'group_names' => $groups->pluck('name')->implode(', '),
        ];
    }

    public static function presentList(ContactList $list, bool $withContacts = false): array
    {
        $payload = [
            'id' => $list->id,
            'name' => $list->name,
            'description' => $list->description,
            'contact_count' => $list->contacts_count ?? $list->contacts()->count(),
            'created_at' => $list->created_at,
            'updated_at' => $list->updated_at,
        ];
        if ($withContacts) {
            $list->loadMissing('contacts.contactGroups');
            $payload['contacts'] = $list->contacts->map(fn (Contact $contact) => [
                'id' => $contact->id,
                'name' => $contact->name,
                'email' => $contact->email,
                'phone' => $contact->phone,
            ])->values();
        }

        return $payload;
    }

    public static function ownedLists(User $user): Collection
    {
        return ContactList::query()
            ->where('user_id', $user->id)
            ->withCount('contacts')
            ->orderBy('name')
            ->get();
    }

    public static function findOwned(User $user, $id): ?ContactList
    {
        if (! $id) {
            return null;
        }

        return ContactList::query()
            ->where('user_id', $user->id)
            ->where('id', (int) $id)
            ->first();
    }

    public static function syncGroups(Contact $contact, User $user, array $groupIds): void
    {
        $wanted = ContactList::query()
            ->where('user_id', $user->id)
            ->whereIn('id', array_values(array_unique(array_map('intval', $groupIds))))
            ->pluck('id');
        $owned = ContactList::query()->where('user_id', $user->id)->pluck('id');
        $current = $contact->lists()->whereIn('contact_lists.id', $owned)->pluck('contact_lists.id');

        $detach = $current->diff($wanted);
        if ($detach->isNotEmpty()) {
            $contact->lists()->detach($detach->all());
        }
        $attach = $wanted->diff($current);
        if ($attach->isNotEmpty()) {
            $contact->lists()->syncWithoutDetaching($attach->all());
        }
    }

    public static function attachNamed(Contact $contact, User $user, string $name): ContactList
    {
        $list = ContactList::findOrCreateNamed($user, $name);
        $contact->lists()->syncWithoutDetaching([$list->id]);

        return $list;
    }

    public static function parseIds($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('intval', $value)));
        }
        if (is_string($value) && trim($value) !== '') {
            return array_values(array_filter(array_map('intval', preg_split('/[,\s]+/', $value))));
        }

        return [];
    }
}
