<?php

namespace App\Policies;

use App\Models\ForkliftBatteryCharging;
use App\Models\User;

class ForkliftBatteryChargingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function view(User $user, ForkliftBatteryCharging $charging): bool
    {
        if ($user->hasPermission('forklift.view')) {
            return true;
        }

        return $user->hasPermission('forklift.operate')
            && ($charging->started_by_user_id === $user->id || $charging->finished_by_user_id === $user->id);
    }

    public function export(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function printSheet(User $user): bool
    {
        return $user->hasPermission('forklift.view');
    }

    public function forceFinish(User $user, ForkliftBatteryCharging $charging): bool
    {
        return $user->hasPermission('forklift.force_checkout')
            || $user->hasPermission('forklift.maintain');
    }

    public function viewMedia(User $user, ForkliftBatteryCharging $charging): bool
    {
        return $this->view($user, $charging);
    }
}
