<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\ForkliftChecklistSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'forklift.view',
        'forklift.create',
        'forklift.update',
        'forklift.delete',
        'forklift.operator_manage',
        'forklift.operate',
        'forklift.force_checkout',
        'forklift.maintain',
    ];

    public function up(): void
    {
        $operatorRole = Role::firstOrCreate(
            ['name' => 'forklift-operator'],
            ['label' => 'Forklift Operator'],
        );

        $permissionIds = [];
        foreach (self::PERMISSIONS as $perm) {
            $permissionIds[$perm] = Permission::firstOrCreate(
                ['name' => $perm],
                [
                    'module' => 'forklift',
                    'label' => ucwords(str_replace(['.', '_'], ' ', $perm)),
                ],
            )->id;
        }

        $operatorRole->permissions()->sync([$permissionIds['forklift.operate']]);

        $roleGrants = [
            'super-admin' => self::PERMISSIONS,
            'management' => ['forklift.view'],
            'it-admin' => ['forklift.view', 'forklift.operator_manage'],
            'ppic' => ['forklift.view'],
            'purchasing' => ['forklift.view'],
            'qc' => ['forklift.view'],
            'warehouse' => ['forklift.view', 'forklift.operator_manage', 'forklift.force_checkout'],
            'production' => ['forklift.view', 'forklift.operator_manage', 'forklift.force_checkout'],
            'engineering' => ['forklift.view', 'forklift.create', 'forklift.update', 'forklift.delete', 'forklift.maintain'],
        ];

        foreach ($roleGrants as $roleName => $perms) {
            $role = Role::where('name', $roleName)->first();
            if ($role === null) {
                continue;
            }

            $ids = array_map(fn (string $perm): int => $permissionIds[$perm], $perms);
            $role->permissions()->syncWithoutDetaching($ids);
        }

        if (Schema::hasTable('forklift_checklist_items') && DB::table('forklift_checklist_items')->count() === 0) {
            (new ForkliftChecklistSeeder)->run();
        }
    }

    public function down(): void
    {
        $permIds = Permission::whereIn('name', self::PERMISSIONS)->pluck('id')->all();
        if ($permIds !== []) {
            DB::table('role_permission')->whereIn('permission_id', $permIds)->delete();
            Permission::whereIn('id', $permIds)->delete();
        }

        $operatorRole = Role::where('name', 'forklift-operator')->first();
        if ($operatorRole !== null) {
            DB::table('role_permission')->where('role_id', $operatorRole->id)->delete();
            DB::table('role_user')->where('role_id', $operatorRole->id)->delete();
            $operatorRole->delete();
        }
    }
};
