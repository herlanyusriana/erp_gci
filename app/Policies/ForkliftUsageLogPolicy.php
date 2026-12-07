<?php

namespace App\Policies;

use App\Models\ForkliftUsageLog;
use App\Models\User;

class ForkliftUsageLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function view(User $user, ForkliftUsageLog $usageLog): bool
    {
        if ($user->hasPermission('forklift.view')) {
            return true;
        }

        return $user->hasPermission('forklift.operate')
            && $usageLog->operator?->user_id === $user->id;
    }

    public function forceCheckout(User $user, ForkliftUsageLog $usageLog): bool
    {
        return $user->hasPermission('forklift.force_checkout');
    }

    public function export(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function viewMedia(User $user, ForkliftUsageLog $usageLog): bool
    {
        return $this->view($user, $usageLog);
    }
}
