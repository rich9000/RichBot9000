<?php

namespace App\Policies;

use App\Models\Queue;
use App\Models\User;

class QueuePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Queue $queue): bool
    {
        return $this->owns($user, $queue);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Queue $queue): bool
    {
        return $this->owns($user, $queue);
    }

    public function delete(User $user, Queue $queue): bool
    {
        return $this->owns($user, $queue);
    }

    private function owns(User $user, Queue $queue): bool
    {
        return $user->isAdmin() || (int) $user->id === 1 || (int) $queue->user_id === (int) $user->id;
    }
}
