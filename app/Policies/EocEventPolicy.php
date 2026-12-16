<?php

namespace App\Policies;

use App\Models\EocEvent;
use App\Models\User;

class EocEventPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Agent and Admin can view events
        return $user->isAgent() || $user->isAdmin();
    }

    public function view(User $user, EocEvent $eocEvent): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, EocEvent $eocEvent): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isAgent() || $user->isAdmin();
    }

    public function delete(User $user, EocEvent $eocEvent): bool
    {
        // Only Admin can delete/archive
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        // Agent and Admin can create events
        return $user->isAgent() || $user->isAdmin();
    }

    public function saveEoc(User $user): bool
    {
        // Agent and Admin can save live search results as EoC events
        return $user->isAgent() || $user->isAdmin();
    }
}