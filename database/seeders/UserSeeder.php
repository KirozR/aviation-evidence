<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // Admin
        $admin = User::firstOrCreate(
            ['email' => 'kirollosadelshaker@gmail.com'],
            [
                'name'     => 'Admin',
                'password' => bcrypt('ChangeMe123!'),
                'role'     => 'Admin',
                'is_active' => true,
            ]
        );
        $admin->assignRole('Admin');

        // Agent
        $agent = User::firstOrCreate(
            ['email' => 'agent@aviation-evidence.local'],
            [
                'name'     => 'Agent User',
                'password' => bcrypt('ChangeMe123!'),
                'role'     => 'Agent',
                'is_active' => true,
            ]
        );
        $agent->assignRole('Agent');
    }
}
