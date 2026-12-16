<?php

namespace App\Policies;

use App\Models\TrustedDomain;
use App\Models\User;

class TrustedDomainPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Agent and Admin can view trusted domains
        return $user->isAgent() || $user->isAdmin();
    }

    public function view(User $user, TrustedDomain $trustedDomain): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, TrustedDomain $trustedDomain): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isAgent() || $user->isAdmin();
    }

    public function delete(User $user, TrustedDomain $trustedDomain): bool
    {
        // Only Admin can delete
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        // Only Admin can create trusted domains
        return $user->isAdmin();
    }

    public function register(User $user): bool
    {
        // Only Admin can manually register domains
        return $user->isAdmin();
    }
}