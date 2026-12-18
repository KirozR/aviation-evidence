<?php

namespace App\Policies;

use App\Models\CourtDecision;
use App\Models\User;

class CourtDecisionPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Agent and Admin can view court decisions
        return $user->isAgent() || $user->isAdmin();
    }

    public function view(User $user, CourtDecision $courtDecision): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, CourtDecision $courtDecision): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isAgent() || $user->isAdmin();
    }

    public function delete(User $user, CourtDecision $courtDecision): bool
    {
        // Only Admin can delete/archive
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        // Agent and Admin can create court decisions
        return $user->isAgent() || $user->isAdmin();
    }
}