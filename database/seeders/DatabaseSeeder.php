<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            AdminUserSeeder::class,
            SettingsSeeder::class,
            SeriesSeeder::class,
            CategorySeeder::class,
            ProductSeeder::class,
        ]);
    }
}
