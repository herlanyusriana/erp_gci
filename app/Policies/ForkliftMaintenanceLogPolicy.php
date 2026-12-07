<?php

namespace App\Policies;

use App\Models\ForkliftMaintenanceLog;
use App\Models\User;

class ForkliftMaintenanceLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function view(User $user, ForkliftMaintenanceLog $maintenanceLog): bool
    {
        if ($user->hasPermission('forklift.view')) {
            return true;
        }

        return $user->hasPermission('forklift.operate')
            && $maintenanceLog->reported_by_user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('forklift.maintain');
    }

    public function maintain(User $user, ForkliftMaintenanceLog $maintenanceLog): bool
    {
        return $user->hasPermission('forklift.maintain');
    }

    public function viewMedia(User $user, ForkliftMaintenanceLog $maintenanceLog): bool
    {
        return $this->view($user, $maintenanceLog);
    }
}
