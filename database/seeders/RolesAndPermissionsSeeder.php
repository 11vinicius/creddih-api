<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guard = 'api';
        $permissions = ['users.view', 'reports.view'];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, $guard);
        }

        Role::findOrCreate('admin', $guard)->syncPermissions($permissions);
        Role::findOrCreate('manager', $guard)->syncPermissions(['reports.view']);
        Role::findOrCreate('user', $guard)->syncPermissions([]);
    }
}