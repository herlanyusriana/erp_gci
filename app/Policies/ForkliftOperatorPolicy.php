<?php

namespace App\Policies;

use App\Models\ForkliftOperator;
use App\Models\User;

class ForkliftOperatorPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function view(User $user, ForkliftOperator $operator): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('forklift.operator_manage');
    }

    public function update(User $user, ForkliftOperator $operator): bool
    {
        return $user->hasPermission('forklift.operator_manage');
    }

    public function delete(User $user, ForkliftOperator $operator): bool
    {
        return $user->hasPermission('forklift.operator_manage');
    }
}
