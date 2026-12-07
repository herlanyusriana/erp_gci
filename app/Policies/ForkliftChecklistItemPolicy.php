<?php

namespace App\Policies;

use App\Models\ForkliftChecklistItem;
use App\Models\User;

class ForkliftChecklistItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('forklift.create');
    }

    public function update(User $user, ForkliftChecklistItem $item): bool
    {
        return $user->hasPermission('forklift.update');
    }

    public function delete(User $user, ForkliftChecklistItem $item): bool
    {
        return $user->hasPermission('forklift.delete');
    }
}
