<?php

namespace App\Policies;

use App\Models\Airport;
use App\Models\User;

class AirportPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Agent and Admin can view airports
        return $user->isAgent() || $user->isAdmin();
    }

    public function view(User $user, Airport $airport): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Airport $airport): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isAgent() || $user->isAdmin();
    }

    public function delete(User $user, Airport $airport): bool
    {
        // Only Admin can delete
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        // Only Admin can create airports
        return $user->isAdmin();
    }
}