<?php

namespace Database\Seeders;

use App\Models\Series;
use Illuminate\Database\Seeder;

class SeriesSeeder extends Seeder
{
    public function run(): void
    {
        $seriesData = [
            [
                'name' => 'Demon Slayer',
                'slug' => 'demon-slayer',
                'description' => 'Breathing styles and Nichirin blades rendered in dynamic resin poses.',
                'accent_color' => '#C94040',
                'sort_order' => 1,
                'is_active' => true,
            ],
            [
                'name' => 'Valorant',
                'slug' => 'valorant',
                'description' => 'Tactical shooters and radiant abilities crafted with crisp geometric bases.',
                'accent_color' => '#5B9CF6',
                'sort_order' => 2,
                'is_active' => true,
            ],
            [
                'name' => 'Zenless Zone Zero',
                'slug' => 'zenless-zone-zero',
                'description' => 'Hollow exploration agents featuring electro-effects and urban styling.',
                'accent_color' => '#4ECDC4',
                'sort_order' => 3,
                'is_active' => true,
            ],
            [
                'name' => 'Jujutsu Kaisen',
                'slug' => 'jujutsu-kaisen',
                'description' => 'Cursed energy techniques, domain expansions, and iconic sorcerers.',
                'accent_color' => '#9B5DE5',
                'sort_order' => 4,
                'is_active' => true,
            ],
            [
                'name' => 'Cyberpunk Edgerunners',
                'slug' => 'cyberpunk-edgerunners',
                'description' => 'Sandevistan velocity trails and neon chrome finishes from Night City.',
                'accent_color' => '#F15BB5',
                'sort_order' => 5,
                'is_active' => true,
            ],
            [
                'name' => 'Genshin Impact',
                'slug' => 'genshin-impact',
                'description' => 'Elemental mastery statues with crystalline resin vision bases.',
                'accent_color' => '#00F5D4',
                'sort_order' => 6,
                'is_active' => true,
            ],
        ];

        foreach ($seriesData as $item) {
            Series::updateOrCreate(['slug' => $item['slug']], $item);
        }
    }
}
