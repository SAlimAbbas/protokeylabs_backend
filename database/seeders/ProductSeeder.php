<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductTag;
use App\Models\ProductVariation;
use App\Models\Review;
use App\Models\Series;
use App\Models\User;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        $demonSlayer = Series::where('slug', 'demon-slayer')->first();
        $valorant = Series::where('slug', 'valorant')->first();
        $zzz = Series::where('slug', 'zenless-zone-zero')->first();
        $jjk = Series::where('slug', 'jujutsu-kaisen')->first();
        $cyberpunk = Series::where('slug', 'cyberpunk-edgerunners')->first();
        $genshin = Series::where('slug', 'genshin-impact')->first();

        $scaleCat = Category::where('slug', '1-7-scale-statues')->first();
        $dioramaCat = Category::where('slug', 'action-dioramas')->first();

        $tagHandPainted = ProductTag::firstOrCreate(['name' => 'Hand Painted', 'slug' => 'hand-painted']);
        $tagResin = ProductTag::firstOrCreate(['name' => '8K UV Resin', 'slug' => '8k-uv-resin']);
        $tagLimited = ProductTag::firstOrCreate(['name' => 'Limited Edition', 'slug' => 'limited-edition']);

        $products = [
            [
                'name' => 'Tanjiro Kamado — Hinokami Kagura',
                'slug' => 'tanjiro-kamado-hinokami-kagura',
                'short_description' => 'Hand-painted resin statue with flame dragon resin effect.',
                'description' => 'Stunning collectible piece capturing Tanjiro mid-strike with the Sun Breathing style. Features multi-layered acrylic flame gradations, metallic sword highlights, and an engraved resin display base.',
                'series_id' => $demonSlayer?->id,
                'category_id' => $dioramaCat?->id,
                'price' => 89.99,
                'compare_price' => 109.99,
                'sku' => 'PKL-DS-001',
                'weight_kg' => 0.95,
                'height_cm' => 26.5,
                'material' => '8K UV Resin & Acrylics',
                'stock_qty' => 15,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => false,
                'media' => [
                    [
                        'url' => 'https://images.unsplash.com/photo-1607604276583-eef5d076aa5f?w=800&auto=format&fit=crop&q=80',
                        'media_type' => 'image',
                        'is_primary' => true,
                    ],
                    [
                        'url' => 'https://images.unsplash.com/photo-1578632767115-351597cf2477?w=800&auto=format&fit=crop&q=80',
                        'media_type' => 'image',
                        'is_primary' => false,
                    ],
                ],
                'variations' => [
                    [
                        'scale' => '1/8',
                        'scale_label' => '1/8 Scale (20-22 cm)',
                        'height_cm' => 21.0,
                        'price' => 89.99,
                        'compare_price' => 109.99,
                        'sku' => 'PKL-DS-001-18',
                        'stock_qty' => 6,
                        'is_default' => false,
                    ],
                    [
                        'scale' => '1/6',
                        'scale_label' => '1/6 Scale (30-32 cm)',
                        'height_cm' => 31.5,
                        'price' => 149.99,
                        'compare_price' => 179.99,
                        'sku' => 'PKL-DS-001-16',
                        'stock_qty' => 5,
                        'is_default' => true,
                    ],
                    [
                        'scale' => '1/4',
                        'scale_label' => '1/4 Scale (46-50 cm)',
                        'height_cm' => 48.0,
                        'price' => 289.99,
                        'compare_price' => 339.99,
                        'sku' => 'PKL-DS-001-14',
                        'stock_qty' => 2,
                        'is_default' => false,
                    ],
                ],
            ],
            [
                'name' => 'Jett — Tailwind Operator',
                'slug' => 'jett-tailwind-operator',
                'short_description' => 'Dynamic pose with wind cloud acrylic base and floating kunai.',
                'description' => 'Hand-painted with vibrant neon wind accents, signature kunai blades, and ultra-crisp facial rendering. Finished with satin coat on garments and glossy eyes.',
                'series_id' => $valorant?->id,
                'category_id' => $scaleCat?->id,
                'price' => 79.99,
                'compare_price' => null,
                'sku' => 'PKL-VAL-001',
                'weight_kg' => 0.80,
                'height_cm' => 24.0,
                'material' => '8K UV Resin',
                'stock_qty' => 12,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => true,
                'media' => [
                    [
                        'url' => 'https://images.unsplash.com/photo-1563089145-599997674d42?w=800&auto=format&fit=crop&q=80',
                        'media_type' => 'image',
                        'is_primary' => true,
                    ],
                ],
                'variations' => [
                    [
                        'scale' => '1/8',
                        'scale_label' => '1/8 Scale (20-22 cm)',
                        'height_cm' => 20.5,
                        'price' => 79.99,
                        'compare_price' => 99.99,
                        'sku' => 'PKL-VAL-001-18',
                        'stock_qty' => 6,
                        'is_default' => false,
                    ],
                    [
                        'scale' => '1/6',
                        'scale_label' => '1/6 Scale (30-32 cm)',
                        'height_cm' => 30.0,
                        'price' => 139.99,
                        'compare_price' => 165.00,
                        'sku' => 'PKL-VAL-001-16',
                        'stock_qty' => 4,
                        'is_default' => true,
                    ],
                    [
                        'scale' => '1/4',
                        'scale_label' => '1/4 Scale (46-50 cm)',
                        'height_cm' => 47.0,
                        'price' => 269.99,
                        'compare_price' => null,
                        'sku' => 'PKL-VAL-001-14',
                        'stock_qty' => 2,
                        'is_default' => false,
                    ],
                ],
            ],
            [
                'name' => 'Anby Demara — Electric Stunner',
                'slug' => 'anby-demara-electric-stunner',
                'short_description' => 'Precision resin figure with translucent lightning sword blade.',
                'description' => 'Crafted with premium matte coat, electro-blade effects, and headphone details. Features dynamic battle posture with stylized urban cobblestone base.',
                'series_id' => $zzz?->id,
                'category_id' => $scaleCat?->id,
                'price' => 94.99,
                'compare_price' => 115.00,
                'sku' => 'PKL-ZZZ-001',
                'weight_kg' => 0.90,
                'height_cm' => 25.0,
                'material' => '8K UV Resin',
                'stock_qty' => 9,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => true,
                'media' => [
                    [
                        'url' => 'https://images.unsplash.com/photo-1568605117036-5fe5e7bab0b7?w=800&auto=format&fit=crop&q=80',
                        'media_type' => 'image',
                        'is_primary' => true,
                    ],
                ],
                'variations' => [
                    [
                        'scale' => '1/8',
                        'scale_label' => '1/8 Scale (20-22 cm)',
                        'height_cm' => 21.0,
                        'price' => 94.99,
                        'compare_price' => 115.00,
                        'sku' => 'PKL-ZZZ-001-18',
                        'stock_qty' => 4,
                        'is_default' => false,
                    ],
                    [
                        'scale' => '1/6',
                        'scale_label' => '1/6 Scale (30-32 cm)',
                        'height_cm' => 31.0,
                        'price' => 159.99,
                        'compare_price' => 189.99,
                        'sku' => 'PKL-ZZZ-001-16',
                        'stock_qty' => 3,
                        'is_default' => true,
                    ],
                    [
                        'scale' => '1/4',
                        'scale_label' => '1/4 Scale (46-50 cm)',
                        'height_cm' => 49.0,
                        'price' => 299.99,
                        'compare_price' => 349.99,
                        'sku' => 'PKL-ZZZ-001-14',
                        'stock_qty' => 2,
                        'is_default' => false,
                    ],
                ],
            ],
            [
                'name' => 'Satoru Gojo — Infinite Void',
                'slug' => 'satoru-gojo-infinite-void',
                'short_description' => 'Masterpiece statue with translucent cosmic sphere base.',
                'description' => 'Depicts Gojo unmasking the Six Eyes. Gloss enamel painted eyes with iridescent purple hollow sphere effect piece.',
                'series_id' => $jjk?->id,
                'category_id' => $dioramaCat?->id,
                'price' => 119.99,
                'compare_price' => 139.99,
                'sku' => 'PKL-JJK-001',
                'weight_kg' => 1.20,
                'height_cm' => 28.0,
                'material' => '8K UV Resin',
                'stock_qty' => 8,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => true,
                'media' => [
                    [
                        'url' => 'https://images.unsplash.com/photo-1563089145-599997674d42?w=800&auto=format&fit=crop&q=80',
                        'media_type' => 'image',
                        'is_primary' => true,
                    ],
                ],
                'variations' => [
                    [
                        'scale' => '1/8',
                        'scale_label' => '1/8 Scale (20-22 cm)',
                        'height_cm' => 22.0,
                        'price' => 119.99,
                        'compare_price' => 139.99,
                        'sku' => 'PKL-JJK-001-18',
                        'stock_qty' => 3,
                        'is_default' => false,
                    ],
                    [
                        'scale' => '1/6',
                        'scale_label' => '1/6 Scale (30-32 cm)',
                        'height_cm' => 33.0,
                        'price' => 189.99,
                        'compare_price' => 219.99,
                        'sku' => 'PKL-JJK-001-16',
                        'stock_qty' => 4,
                        'is_default' => true,
                    ],
                    [
                        'scale' => '1/4',
                        'scale_label' => '1/4 Scale (46-50 cm)',
                        'height_cm' => 52.0,
                        'price' => 349.99,
                        'compare_price' => 399.99,
                        'sku' => 'PKL-JJK-001-14',
                        'stock_qty' => 1,
                        'is_default' => false,
                    ],
                ],
            ],
        ];

        $user = User::first();

        foreach ($products as $data) {
            $media = $data['media'] ?? [];
            $variations = $data['variations'] ?? [];
            unset($data['media'], $data['variations']);

            $slug = $data['slug'];
            $product = Product::withTrashed()->where('slug', $slug)->first();
            if ($product) {
                $product->restore();
                $product->update($data);
            } else {
                $product = Product::create($data);
            }

            // Images & Videos
            $product->images()->delete();
            foreach ($media as $idx => $m) {
                ProductImage::create([
                    'product_id' => $product->id,
                    'url' => $m['url'],
                    'media_type' => $m['media_type'] ?? 'image',
                    'is_primary' => !empty($m['is_primary']),
                    'sort_order' => $idx,
                ]);
            }

            // Scale & Height Variations (update in place to preserve existing variation IDs)
            foreach ($variations as $idx => $v) {
                ProductVariation::updateOrCreate(
                    ['product_id' => $product->id, 'scale' => $v['scale']],
                    [
                        'scale_label' => $v['scale_label'],
                        'height_cm' => $v['height_cm'],
                        'price' => $v['price'],
                        'compare_price' => $v['compare_price'] ?? null,
                        'sku' => $v['sku'],
                        'stock_qty' => $v['stock_qty'],
                        'is_default' => !empty($v['is_default']),
                        'sort_order' => $idx,
                    ]
                );
            }

            // Tags
            $product->tags()->syncWithoutDetaching([$tagHandPainted->id, $tagResin->id, $tagLimited->id]);

            // Sample verified review (local development only)
            if (app()->environment('local') && $user) {
                Review::firstOrCreate(
                    ['product_id' => $product->id, 'user_id' => $user->id],
                    [
                        'rating' => 5,
                        'title' => 'Absolute grail statue — paint is breathtaking!',
                        'body' => 'Received this piece in heavy custom foam packaging. The micro details on the sword and flame gradients exceed mass factory figures by a mile. 10/10 studio work.',
                        'is_approved' => true,
                        'admin_reply' => 'Thank you for collecting with ProtoKeyLabs! Enjoy the centerpiece.',
                        'admin_replied_at' => now(),
                    ]
                );
            }
        }

        // Create Promo Coupons
        Coupon::updateOrCreate(
            ['code' => 'PROTO10'],
            [
                'type' => 'percent',
                'value' => 10.00,
                'min_order_value' => 50.00,
                'is_active' => true,
            ]
        );

        Coupon::updateOrCreate(
            ['code' => 'SAVE20'],
            [
                'type' => 'fixed',
                'value' => 20.00,
                'min_order_value' => 100.00,
                'is_active' => true,
            ]
        );
    }
}
