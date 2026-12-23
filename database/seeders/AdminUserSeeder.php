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

        $adminRole = Role::findOrCreate('admin', $guard);
        $managerRole = Role::findOrCreate('manager', $guard);
        Role::findOrCreate('user', $guard);

        foreach (['users.view', 'reports.view'] as $permissionName) {
            $permission = Permission::findOrCreate($permissionName, $guard);
            $adminRole->givePermissionTo($permission);
        }

        // Opcional: permissões iniciais para gerente (ajuste conforme suas policies/middlewares)
        $managerRole->syncPermissions([]);

        $admins = [
            [
                'name' => env('ADMIN_NAME', 'Vinicius'),
                'email' => env('ADMIN_EMAIL', 'vinicius@gmail.com'),
                'password' => env('ADMIN_PASSWORD', 'vinicesar7813'),
            ],
            [
                'name' => env('ADMIN_2_NAME', 'Enio'),
                'email' => env('ADMIN_2_EMAIL', 'enio@gmail.com'),
                'password' => env('ADMIN_2_PASSWORD', 'Vini@1234'),
            ],
        ];

        foreach ($admins as $adminData) {
            $admin = User::query()->updateOrCreate(
                ['email' => $adminData['email']],
                [
                    'name' => $adminData['name'],
                    'password' => $adminData['password'],
                    'email_verified_at' => now(),
                ]
            );

            $admin->syncRoles([$adminRole]);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
}