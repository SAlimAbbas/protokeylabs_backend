<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $seeders = [
            AdminUserSeeder::class,
            SettingsSeeder::class,
            SeriesSeeder::class,
            CategorySeeder::class,
        ];

        if (app()->environment('local')) {
            $seeders[] = ProductSeeder::class;
        }

        $this->call($seeders);
    }
}
