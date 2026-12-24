<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'admin@deployin.test'],
            [
                'name' => 'Administrator DeployIn',
                'password' => Hash::make('password123'),
                'role' => 'admin',
            ]
        );

        User::updateOrCreate(
            ['email' => 'pro@deployin.test'],
            [
                'name' => 'Pro Developer',
                'password' => Hash::make('password123'),
                'role' => 'pro',
            ]
        );

        User::updateOrCreate(
            ['email' => 'student@deployin.test'],
            [
                'name' => 'Student Free',
                'password' => Hash::make('password123'),
                'role' => 'free',
            ]
        );
    }
}
