<?php

namespace App\Policies;

use App\Models\Country;
use App\Models\User;

class CountryPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Agent and Admin can view countries
        return $user->isAgent() || $user->isAdmin();
    }

    public function view(User $user, Country $country): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Country $country): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isAgent() || $user->isAdmin();
    }

    public function delete(User $user, Country $country): bool
    {
        // Only Admin can delete
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        // Only Admin can create countries
        return $user->isAdmin();
    }
}