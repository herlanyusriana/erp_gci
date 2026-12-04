<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MaterialIssueFifoOverride;
use App\Models\User;

class MaterialIssueFifoOverridePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['stock.issue', 'stock.issue_approve']);
    }

    public function view(User $user, MaterialIssueFifoOverride $override): bool
    {
        return $this->viewAny($user);
    }

    public function decide(User $user, MaterialIssueFifoOverride $override): bool
    {
        return $user->hasPermission('stock.issue_approve');
    }
}
