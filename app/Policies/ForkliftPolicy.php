<?php

namespace App\Policies;

use App\Models\Forklift;
use App\Models\User;

class ForkliftPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function view(User $user, Forklift $forklift): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('forklift.create');
    }

    public function update(User $user, Forklift $forklift): bool
    {
        return $user->hasPermission('forklift.update');
    }

    public function delete(User $user, Forklift $forklift): bool
    {
        return $user->hasPermission('forklift.delete');
    }

    public function printLabel(User $user, Forklift $forklift): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function releaseFromMaintenance(User $user, Forklift $forklift): bool
    {
        return $user->hasPermission('forklift.maintain');
    }
}
