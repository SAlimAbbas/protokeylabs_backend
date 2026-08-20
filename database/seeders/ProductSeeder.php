<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductTag;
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
                'short_description' => 'Hand-painted 25cm resin statue with flame dragon resin effect.',
                'description' => 'Stunning collectible piece capturing Tanjiro mid-strike with the Sun Breathing style. Features multi-layered acrylic flame gradations, metallic sword highlights, and an engraved resin display base.',
                'series_id' => $demonSlayer?->id,
                'category_id' => $dioramaCat?->id,
                'price' => 89.99,
                'compare_price' => 109.99,
                'sku' => 'PKL-DS-001',
                'weight_kg' => 0.95,
                'height_cm' => 26.5,
                'material' => '8K UV Resin & Acrylics',
                'stock_qty' => 4,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => false,
                'images' => [
                    'https://images.unsplash.com/photo-1607604276583-eef5d076aa5f?w=800&auto=format&fit=crop&q=80',
                    'https://images.unsplash.com/photo-1578632767115-351597cf2477?w=800&auto=format&fit=crop&q=80',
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
                'stock_qty' => 7,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => true,
                'images' => [
                    'https://images.unsplash.com/photo-1563089145-599997674d42?w=800&auto=format&fit=crop&q=80',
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
                'stock_qty' => 3,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => true,
                'images' => [
                    'https://images.unsplash.com/photo-1568605117036-5fe5e7bab0b7?w=800&auto=format&fit=crop&q=80',
                ],
            ],
            [
                'name' => 'Nezuko Kamado — Demon Form Awakening',
                'slug' => 'nezuko-kamado-awakening',
                'short_description' => '22cm resin statue with botanical demon vein detailing.',
                'description' => 'Hand-painted gradients on hair ribbons and bamboo muzzle. Translucent pink blood demon art swirls encircle the base.',
                'series_id' => $demonSlayer?->id,
                'category_id' => $scaleCat?->id,
                'price' => 84.99,
                'compare_price' => null,
                'sku' => 'PKL-DS-002',
                'weight_kg' => 0.85,
                'height_cm' => 22.0,
                'material' => '8K UV Resin',
                'stock_qty' => 5,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => false,
                'images' => [
                    'https://images.unsplash.com/photo-1578632767115-351597cf2477?w=800&auto=format&fit=crop&q=80',
                ],
            ],
            [
                'name' => 'Satoru Gojo — Infinite Void',
                'slug' => 'satoru-gojo-infinite-void',
                'short_description' => '28cm masterpiece statue with translucent cosmic sphere base.',
                'description' => 'Depicts Gojo unmasking the Six Eyes. Gloss enamel painted eyes with iridescent purple hollow sphere effect piece.',
                'series_id' => $jjk?->id,
                'category_id' => $dioramaCat?->id,
                'price' => 119.99,
                'compare_price' => 139.99,
                'sku' => 'PKL-JJK-001',
                'weight_kg' => 1.20,
                'height_cm' => 28.0,
                'material' => '8K UV Resin',
                'stock_qty' => 2,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => true,
                'images' => [
                    'https://images.unsplash.com/photo-1563089145-599997674d42?w=800&auto=format&fit=crop&q=80',
                ],
            ],
            [
                'name' => 'Raiden Shogun — Musou no Hitotachi',
                'slug' => 'raiden-shogun-musou',
                'short_description' => '27cm Electro Archon statue with glowing purple tachi blade.',
                'description' => 'Exquisite kimono pattern painting with gold foil transfers, braided violet hair gradient, and stormy thunder base.',
                'series_id' => $genshin?->id,
                'category_id' => $scaleCat?->id,
                'price' => 109.99,
                'compare_price' => null,
                'sku' => 'PKL-GEN-001',
                'weight_kg' => 1.10,
                'height_cm' => 27.0,
                'material' => '8K UV Resin',
                'stock_qty' => 6,
                'low_stock_threshold' => 5,
                'is_active' => true,
                'is_featured' => true,
                'is_new_arrival' => false,
                'images' => [
                    'https://images.unsplash.com/photo-1607604276583-eef5d076aa5f?w=800&auto=format&fit=crop&q=80',
                ],
            ],
        ];

        $user = User::first();

        foreach ($products as $data) {
            $images = $data['images'];
            unset($data['images']);

            $product = Product::updateOrCreate(['slug' => $data['slug']], $data);

            // Images
            foreach ($images as $idx => $url) {
                ProductImage::firstOrCreate(
                    ['product_id' => $product->id, 'url' => $url],
                    ['is_primary' => $idx === 0, 'sort_order' => $idx]
                );
            }

            // Tags
            $product->tags()->syncWithoutDetaching([$tagHandPainted->id, $tagResin->id, $tagLimited->id]);

            // Sample verified review
            if ($user) {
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
