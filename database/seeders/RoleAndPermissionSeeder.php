<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

class RoleAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        // Create permissions
        $permissions = [
            'view claims',
            'create claims',
            'edit claims',
            'delete claims',
            'import claims',
            'export claims',
            'search disruptions',
            'manage users',
            'manage settings',
            'view audit log',
            'approve batch actions',
            'manage roles',
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        // Create roles
        $adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $agentRole = Role::firstOrCreate(['name' => 'Agent', 'guard_name' => 'web']);

        // Admin gets everything
        $adminRole->givePermissionTo($permissions);

        // Agent gets scoped permissions
        $agentRole->givePermissionTo([
            'view claims',
            'create claims',
            'edit claims',
            'search disruptions',
            'export claims',
        ]);
    }
}
