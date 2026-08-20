<?php

namespace Database\Seeders;

use App\Models\AdminUser;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        // Filament Admin Superuser
        AdminUser::updateOrCreate(
            ['email' => 'admin@protokeylab.com'],
            [
                'name' => 'ProtoKeyLabs Admin',
                'password' => Hash::make('password123'),
                'is_super_admin' => true,
            ]
        );

        // Demo Storefront Collector User
        User::updateOrCreate(
            ['email' => 'collector@protokeylab.com'],
            [
                'name' => 'Alim Collector',
                'password' => Hash::make('password123'),
                'phone' => '+91 98765 43210',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );
    }
}
