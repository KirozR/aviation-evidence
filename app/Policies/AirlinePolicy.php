<?php

namespace App\Policies;

use App\Models\Airline;
use App\Models\User;

class AirlinePolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Agent and Admin can view airlines
        return $user->isAgent() || $user->isAdmin();
    }

    public function view(User $user, Airline $airline): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Airline $airline): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isAgent() || $user->isAdmin();
    }

    public function delete(User $user, Airline $airline): bool
    {
        // Only Admin can delete
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        // Only Admin can create airlines
        return $user->isAdmin();
    }
}