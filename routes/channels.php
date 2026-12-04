<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('issue-out-monitoring', function (User $user): bool {
    return $user->hasAnyPermission(['stock.issue', 'stock.issue_approve']);
});
