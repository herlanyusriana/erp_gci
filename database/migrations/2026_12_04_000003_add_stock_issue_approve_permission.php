<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::firstOrCreate(
            ['name' => 'stock.issue_approve'],
            ['module' => 'stock', 'label' => 'Approve FIFO Override Material Issue'],
        );

        Role::query()
            ->whereIn('name', ['super-admin', 'management', 'ppic'])
            ->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching([$permission->id]));
    }

    public function down(): void
    {
        $permission = Permission::query()->where('name', 'stock.issue_approve')->first();
        if ($permission !== null) {
            $permission->roles()->detach();
            $permission->delete();
        }
    }
};
