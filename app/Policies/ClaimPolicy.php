<?php

namespace App\Policies;

use App\Models\Claim;
use App\Models\User;

class ClaimPolicy
{
    public function view(User $user, Claim $claim): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Agent can view assigned or unassigned claims
        return $claim->assigned_to === $user->id || is_null($claim->assigned_to);
    }

    public function update(User $user, Claim $claim): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $claim->assigned_to === $user->id || is_null($claim->assigned_to);
    }

    public function delete(User $user, Claim $claim): bool
    {
        // Only Admin can delete/archive
        return $user->isAdmin();
    }

    public function assess(User $user, Claim $claim): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $claim->assigned_to === $user->id || is_null($claim->assigned_to);
    }
}
