<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['name' => '1/7 Scale Statues', 'slug' => '1-7-scale-statues', 'description' => 'High-detail showcase centerpiece statues ~25cm.'],
            ['name' => 'Chibi Miniatures', 'slug' => 'chibi-miniatures', 'description' => 'Stylized compact desk companions ~10cm.'],
            ['name' => 'Action Dioramas', 'slug' => 'action-dioramas', 'description' => 'Complex scenic bases with elemental resin VFX.'],
            ['name' => 'Custom Commissions', 'slug' => 'custom-commissions', 'description' => 'Made-to-order one-of-a-kind collector builds.'],
        ];

        foreach ($categories as $cat) {
            Category::updateOrCreate(['slug' => $cat['slug']], $cat);
        }
    }
}
