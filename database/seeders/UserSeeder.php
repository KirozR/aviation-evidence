<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // Passwords come from the environment in real deployments;
        // the fallback is a development-only default.
        $adminPassword = env('ADMIN_PASSWORD') ?: 'ChangeMe123!';
        $agentPassword = env('AGENT_PASSWORD') ?: 'ChangeMe123!';

        // Admin
        $admin = User::updateOrCreate(
            ['email' => 'kirollosadelshaker@gmail.com'],
            [
                'name' => 'Admin',
                'password' => bcrypt($adminPassword),
                'role' => 'Admin',
                'is_active' => true,
            ]
        );
        $admin->assignRole('Admin');

        // Agent
        $agent = User::updateOrCreate(
            ['email' => 'agent@aviation-evidence.local'],
            [
                'name' => 'Agent User',
                'password' => bcrypt($agentPassword),
                'role' => 'Agent',
                'is_active' => true,
            ]
        );
        $agent->assignRole('Agent');
    }
}
