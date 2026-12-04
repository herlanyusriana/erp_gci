<?php

namespace App\Policies;

use App\Models\MaterialIssue;
use App\Models\User;

class MaterialIssuePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['stock.issue', 'stock.issue_approve']);
    }

    public function view(User $user, MaterialIssue $materialIssue): bool
    {
        return $this->viewAny($user);
    }
}
