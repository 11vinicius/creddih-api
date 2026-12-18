<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guard = 'api';

        $role = Role::findOrCreate('admin', $guard);

        foreach (['users.view', 'reports.view'] as $permissionName) {
            $permission = Permission::findOrCreate($permissionName, $guard);
            $role->givePermissionTo($permission);
        }

        $email = env('ADMIN_EMAIL', 'admin@exemplo.com');

        $admin = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => env('ADMIN_NAME', 'Administrador'),
                'password' => env('ADMIN_PASSWORD', 'Mudar@123456'),
                'email_verified_at' => now(),
            ]
        );

        $admin->syncRoles([$role]);
    }
}