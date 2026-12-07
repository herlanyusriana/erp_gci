<?php

namespace App\Policies;

use App\Models\ForkliftInspection;
use App\Models\User;

class ForkliftInspectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function view(User $user, ForkliftInspection $inspection): bool
    {
        if ($user->hasPermission('forklift.view')) {
            return true;
        }

        return $user->hasPermission('forklift.operate')
            && $inspection->operator?->user_id === $user->id;
    }

    public function viewMedia(User $user, ForkliftInspection $inspection): bool
    {
        return $this->view($user, $inspection);
    }
}
