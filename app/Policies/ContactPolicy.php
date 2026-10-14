<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;

class ContactPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Contact $contact): bool
    {
        if ($user->isAdmin() || (int) $user->id === 1 || (int) $contact->user_id === (int) $user->id) {
            return true;
        }

        return $contact->contactGroups()
            ->where('groupable_type', User::class)
            ->where('groupable_id', $user->id)
            ->where('type', '!=', 'deleted')
            ->exists();
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Contact $contact): bool
    {
        return $this->view($user, $contact);
    }

    public function delete(User $user, Contact $contact): bool
    {
        return $user->isAdmin() || $user->id === 1 || (int) $contact->user_id === (int) $user->id;
    }
}
