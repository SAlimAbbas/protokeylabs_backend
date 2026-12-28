<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Coupon;
use App\Models\CurrencyRate;
use App\Models\Product;
use App\Models\Series;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCatalogInrVersionWeeksAndSoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        CurrencyRate::updateOrCreate(['code' => 'USD'], ['rate' => 1.0, 'fetched_at' => now()]);
        CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 85.0, 'fetched_at' => now()]);
    }

    protected function makeAdmin(): AdminUser
    {
        return AdminUser::create([
            'name' => 'Catalog Admin',
            'email' => 'catalog-admin@protokeylab.com',
            'password' => Hash::make('VeryStrongAdminPass#2026!'),
            'is_super_admin' => true,
        ]);
    }

    protected function makeCustomer(): User
    {
        return User::create([
            'name' => 'Verified Collector',
            'email' => 'collector@example.com',
            'password' => Hash::make('VeryStrongUserPass#2026!'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
    }

    public function test_admin_inr_pricing_allows_free_edits_without_floor_and_keeps_compare_null_by_default(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $img1 = 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/products/mask-off.webp';
        $img2 = 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/products/mask-on.webp';

        $createRes = $this->postJson('/api/admin/products', [
            'name' => 'Ichigo Kurosaki Statue',
            'sku' => 'PKL-BL-001',
            'price_inr' => 15000,
            'compare_price_inr' => 17000,
            'short_description' => 'Hand-painted 1/6 resin statue.',
            'description' => '<p>Detailed Hollow Mask release.</p>',
            'stock_qty' => 6,
            'estimated_weeks_min' => 4,
            'estimated_weeks_max' => 8,
            'is_active' => true,
            'images' => [
                ['url' => $img1, 'media_type' => 'image', 'is_primary' => true],
                ['url' => $img2, 'media_type' => 'image', 'is_primary' => false],
            ],
            'variations' => [
                [
                    'scale' => '1/6',
                    'version' => 'Without Mask',
                    'height_cm' => 31.5,
                    'price_inr' => 15000,
                    'stock_qty' => 4,
                    'is_default' => true,
                    'image_urls' => [$img1],
                ],
                [
                    'scale' => '1/6',
                    'version' => 'With Mask',
                    'version_extra_inr' => 2000,
                    'height_cm' => 31.5,
                    'price_inr' => 17000,
                    'stock_qty' => 2,
                    'is_default' => false,
                    'image_urls' => [$img2],
                ],
            ],
        ])->assertOk();

        $productId = (int) $createRes->json('product.id');
        $slug = (string) $createRes->json('product.slug');
        $vars = $createRes->json('product.variations');
        $this->assertCount(2, $vars);
        $this->assertEquals(15000.0, (float) $createRes->json('product.price_inr'));
        $this->assertEquals(round(15000 / 85, 2), (float) $createRes->json('product.price'));
        $this->assertEquals(4, (int) $createRes->json('product.estimated_weeks_min'));
        $this->assertEquals(8, (int) $createRes->json('product.estimated_weeks_max'));
        $this->assertSame('Without Mask', $vars[0]['version']);
        $this->assertSame([$img1], $vars[0]['image_urls']);
        $this->assertSame('With Mask', $vars[1]['version']);
        $this->assertEquals(2000.0, (float) $vars[1]['version_extra_inr']);
        $this->assertSame([$img2], $vars[1]['image_urls']);

        // Switching default to a lower-priced existing variation (15000 vs 17000) and adding a new higher-priced variation must pass
        // Legacy rounding tolerance (e.g. 8375 vs 8375.20 on first INR conversion) must also pass cleanly
        $this->putJson("/api/admin/products/{$productId}", [
            'name' => 'Ichigo Kurosaki Statue',
            'sku' => 'PKL-BL-001',
            'price_inr' => 15000,
            'short_description' => 'Hand-painted 1/6 resin statue.',
            'description' => '<p>Detailed Hollow Mask release.</p>',
            'stock_qty' => 8,
            'estimated_weeks_min' => 4,
            'estimated_weeks_max' => 8,
            'variations' => [
                [
                    'id' => $vars[0]['id'],
                    'scale' => '1/6',
                    'version' => 'Without Mask',
                    'price_inr' => 15000,
                    'stock_qty' => 4,
                    'is_default' => true,
                ],
                [
                    'id' => $vars[1]['id'],
                    'scale' => '1/6',
                    'version' => 'With Mask',
                    'price_inr' => 17000,
                    'stock_qty' => 2,
                    'is_default' => false,
                ],
                [
                    'scale' => '1/4',
                    'version' => 'Double Character',
                    'price_inr' => 28000,
                    'stock_qty' => 2,
                    'is_default' => false,
                ],
            ],
        ])->assertOk();

        // Admin can freely lower or raise prices on subsequent edits without any minimum price restriction
        $lowerRes = $this->putJson("/api/admin/products/{$productId}", [
            'name' => 'Ichigo Kurosaki Statue',
            'sku' => 'PKL-BL-001',
            'price_inr' => 14000,
            'compare_price_inr' => null,
            'short_description' => 'Hand-painted 1/6 resin statue.',
            'description' => '<p>Detailed Hollow Mask release.</p>',
            'stock_qty' => 6,
            'estimated_weeks_min' => 4,
            'estimated_weeks_max' => 8,
            'variations' => [
                [
                    'id' => $vars[0]['id'],
                    'scale' => '1/6',
                    'version' => 'Without Mask',
                    'price_inr' => 14000,
                    'compare_price_inr' => null,
                    'stock_qty' => 4,
                    'is_default' => true,
                ],
            ],
        ])->assertOk();

        $this->assertEquals(14000.0, (float) $lowerRes->json('product.price_inr'));
        $this->assertNull($lowerRes->json('product.compare_price'));
        $this->assertNull($lowerRes->json('product.compare_price_inr'));

        // Raising or editing again succeeds cleanly without any floor lock
        $legacy = Product::create([
            'name' => 'Legacy USD Statue',
            'price' => 89.99,
            'price_inr' => null,
            'short_description' => 'Legacy item',
            'description' => '<p>Legacy item</p>',
            'stock_qty' => 3,
            'is_active' => true,
        ]);
        $legacyVar = $legacy->variations()->create([
            'scale' => '1/8',
            'price' => 89.99,
            'price_inr' => null,
            'stock_qty' => 3,
            'is_default' => true,
        ]);
        $this->putJson("/api/admin/products/{$legacy->id}", [
            'name' => 'Legacy USD Statue',
            'price_inr' => floor(89.99 * 85),
            'short_description' => 'Legacy item',
            'description' => '<p>Legacy item</p>',
            'stock_qty' => 3,
            'variations' => [
                [
                    'id' => $legacyVar->id,
                    'scale' => '1/8',
                    'price_inr' => floor(89.99 * 85),
                    'stock_qty' => 3,
                    'is_default' => true,
                ],
            ],
        ])->assertOk();

        // Increasing price_inr to 18000 succeeds and recalculates USD
        $upRes = $this->putJson("/api/admin/products/{$productId}", [
            'name' => 'Ichigo Kurosaki Statue',
            'sku' => 'PKL-BL-001',
            'price_inr' => 18000,
            'short_description' => 'Hand-painted 1/6 resin statue.',
            'description' => '<p>Detailed Hollow Mask release.</p>',
            'stock_qty' => 6,
            'estimated_weeks_min' => 4,
            'estimated_weeks_max' => 8,
            'is_active' => true,
            'images' => [
                ['url' => $img2, 'media_type' => 'image', 'is_primary' => true],
                ['url' => $img1, 'media_type' => 'image', 'is_primary' => false],
            ],
            'variations' => [
                [
                    'id' => $vars[0]['id'],
                    'scale' => '1/6',
                    'version' => 'Without Mask',
                    'price_inr' => 18000,
                    'stock_qty' => 4,
                    'is_default' => true,
                    'image_urls' => [$img1],
                ],
                [
                    'id' => $vars[1]['id'],
                    'scale' => '1/6',
                    'version' => 'With Mask',
                    'price_inr' => 19500,
                    'stock_qty' => 2,
                    'is_default' => false,
                    'image_urls' => [$img2],
                ],
            ],
        ])->assertOk();

        $this->assertEquals(18000.0, (float) $upRes->json('product.price_inr'));
        $this->assertEquals(round(18000 / 85, 2), (float) $upRes->json('product.price'));

        // Public product detail exposes version, mapped image_urls, and delivery weeks
        $publicRes = $this->getJson("/api/products/{$slug}")->assertOk();
        $this->assertSame(4, $publicRes->json('product.estimated_weeks_min'));
        $this->assertSame(8, $publicRes->json('product.estimated_weeks_max'));
        $this->assertSame('With Mask', $publicRes->json('product.variations.1.version'));
        $this->assertSame([$img2], $publicRes->json('product.variations.1.image_urls'));
    }

    public function test_shipping_zones_support_inr_rates_and_weeks_and_quote_exposes_weeks(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $zoneRes = $this->postJson('/api/admin/shipping-zones', [
            'name' => 'India Studio Delivery',
            'standard_rate_inr' => 425,
            'express_rate_inr' => 850,
            'free_shipping_threshold_inr' => 8500,
            'estimated_weeks_min' => 4,
            'estimated_weeks_max' => 8,
            'cod_allowed' => true,
            'is_active' => true,
            'countries' => [
                ['iso2' => 'IN', 'name' => 'India'],
            ],
        ])->assertStatus(201);

        $this->assertEquals(5.0, (float) $zoneRes->json('zone.standard_rate_usd'));
        $this->assertEquals(4, (int) $zoneRes->json('zone.estimated_weeks_min'));
        $this->assertEquals(8, (int) $zoneRes->json('zone.estimated_weeks_max'));

        $product = Product::create([
            'name' => 'Masked Hunter',
            'price' => 100.00,
            'price_inr' => 8500.00,
            'short_description' => 'Resin statue',
            'description' => '<p>Resin statue</p>',
            'stock_qty' => 5,
            'estimated_weeks_min' => 5,
            'estimated_weeks_max' => 9,
            'is_active' => true,
        ]);

        $quoteRes = $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'shipping_country' => 'India',
            'shipping_country_code' => 'IN',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertOk();

        $this->assertSame(4, $quoteRes->json('quote.estimated_weeks_min'));
        $this->assertSame(8, $quoteRes->json('quote.estimated_weeks_max'));
        $this->assertSame(5, $quoteRes->json('quote.product_estimated_weeks_min'));
        $this->assertSame(9, $quoteRes->json('quote.product_estimated_weeks_max'));
    }

    public function test_soft_deleted_series_category_product_coupon_and_collection_can_be_recreated_with_same_name(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        // Series: create -> delete -> recreate exact same name & slug
        $s1 = $this->postJson('/api/admin/series', [
            'name' => 'Bleach',
            'accent_color' => '#E8A03A',
            'is_active' => true,
        ])->assertStatus(201);
        $s1Id = (int) $s1->json('series.id');
        $this->assertSame('bleach', $s1->json('series.slug'));

        $this->deleteJson("/api/admin/series/{$s1Id}")->assertOk();

        $s2 = $this->postJson('/api/admin/series', [
            'name' => 'Bleach',
            'accent_color' => '#E8A03A',
            'is_active' => true,
        ])->assertStatus(201);
        $this->assertSame('bleach', $s2->json('series.slug'));
        $this->assertNotSame($s1Id, $s2->json('series.id'));

        // Category: create -> delete -> recreate exact same name
        $c1 = $this->postJson('/api/admin/categories', ['name' => 'Limited Busts'])->assertOk();
        $c1Id = (int) $c1->json('category.id');
        $this->deleteJson("/api/admin/categories/{$c1Id}")->assertOk();
        $c2 = $this->postJson('/api/admin/categories', ['name' => 'Limited Busts'])->assertOk();
        $this->assertSame('limited-busts', $c2->json('category.slug'));

        // Product: create -> delete -> recreate exact same SKU & title
        $p1 = $this->postJson('/api/admin/products', [
            'name' => 'Byakuya Bankai',
            'sku' => 'PKL-BYA-01',
            'price_inr' => 15000,
            'short_description' => 'Senbonzakura diorama',
            'description' => '<p>Senbonzakura diorama</p>',
            'stock_qty' => 3,
            'is_active' => true,
        ])->assertOk();
        $p1Id = (int) $p1->json('product.id');
        $this->deleteJson("/api/admin/products/{$p1Id}")->assertOk();
        $p2 = $this->postJson('/api/admin/products', [
            'name' => 'Byakuya Bankai',
            'sku' => 'PKL-BYA-01',
            'price_inr' => 15000,
            'short_description' => 'Senbonzakura diorama',
            'description' => '<p>Senbonzakura diorama</p>',
            'stock_qty' => 3,
            'is_active' => true,
        ])->assertOk();
        $this->assertSame('PKL-BYA-01', $p2->json('product.sku'));
        $this->assertSame('byakuya-bankai', $p2->json('product.slug'));

        // Coupon: create -> delete -> recreate exact same code
        $cp1 = $this->postJson('/api/admin/coupons', [
            'code' => 'BLEACH10',
            'type' => 'fixed',
            'value_inr' => 850,
            'min_order_value_inr' => 4250,
        ])->assertOk();
        $cp1Id = (int) $cp1->json('coupon.id');
        $this->deleteJson("/api/admin/coupons/{$cp1Id}")->assertOk();
        $cp2 = $this->postJson('/api/admin/coupons', [
            'code' => 'BLEACH10',
            'type' => 'fixed',
            'value_inr' => 850,
            'min_order_value_inr' => 4250,
        ])->assertOk();
        $this->assertSame('BLEACH10', $cp2->json('coupon.code'));
        $this->assertEquals(10.0, (float) $cp2->json('coupon.value'));

        // Collection: create -> delete -> recreate exact same name
        $col1 = $this->postJson('/api/admin/collections', [
            'name' => 'Soul Society',
            'type' => 'rule',
            'rule' => 'featured',
        ])->assertStatus(201);
        $col1Id = (int) $col1->json('collection.id');
        $this->deleteJson("/api/admin/collections/{$col1Id}")->assertOk();
        $col2 = $this->postJson('/api/admin/collections', [
            'name' => 'Soul Society',
            'type' => 'rule',
            'rule' => 'featured',
        ])->assertStatus(201);
        $this->assertSame('soul-society', $col2->json('collection.slug'));
    }

    public function test_cart_and_checkout_persist_variation_version(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer, [], 'sanctum');

        app(SettingService::class)->set('ship_to_unlisted_countries', '1', 'shipping', false);
        app(SettingService::class)->set('cod_enabled', '1', 'shipping', false);

        $product = Product::create([
            'name' => 'Kaneki Ken',
            'price' => 100.00,
            'price_inr' => 8500.00,
            'short_description' => 'Tokyo Ghoul statue',
            'description' => '<p>Tokyo Ghoul statue</p>',
            'stock_qty' => 5,
            'is_active' => true,
        ]);
        $variation = $product->variations()->create([
            'scale' => '1/6',
            'version' => 'With Mask',
            'height_cm' => 30.0,
            'price' => 120.00,
            'price_inr' => 10200.00,
            'stock_qty' => 5,
            'is_default' => true,
        ]);
        $secondVersion = $product->variations()->create([
            'scale' => '1/6',
            'version' => 'Without Mask',
            'height_cm' => 30.0,
            'price' => 100.00,
            'price_inr' => 8500.00,
            'stock_qty' => 5,
            'is_default' => false,
        ]);

        $cartRes = $this->postJson('/api/account/cart/add', [
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'qty' => 1,
        ])->assertOk();
        $this->assertSame('With Mask', $cartRes->json('items.0.version'));

        $this->postJson('/api/account/cart/add', [
            'product_id' => $product->id,
            'variation_id' => $secondVersion->id,
            'qty' => 1,
        ])->assertOk();

        // Removing only one version on the same 1/6 scale must leave the other version intact
        $afterDelete = $this->deleteJson("/api/account/cart/{$product->id}", [
            'scale' => '1/6',
            'variation_id' => $secondVersion->id,
        ])->assertOk();
        $this->assertCount(1, $afterDelete->json('items'));
        $this->assertSame('With Mask', $afterDelete->json('items.0.version'));

        $orderRes = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Test Collector',
            'shipping_phone' => '+919999999999',
            'shipping_address_line1' => '12 Studio Street',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'Uttar Pradesh',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_country_code' => 'IN',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertOk();

        $this->assertSame('With Mask', $orderRes->json('order.items.0.version'));
    }

    public function test_non_scale_product_with_custom_fields_and_exact_fixed_inr_quote(): void
    {
        CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 92.9513, 'fetched_at' => now()]);
        Cache::flush();

        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $createRes = $this->postJson('/api/admin/products', [
            'name' => 'Hollow Knight Artisan Keycaps',
            'sku' => 'PKL-KC-001',
            'price_inr' => 24000,
            'short_description' => 'Hand-cast artisan resin keycap set.',
            'description' => '<p>MX cross-stem artisan resin keycaps.</p>',
            'stock_qty' => 5,
            'has_scales' => false,
            'custom_fields' => [
                ['label' => 'Keycap Profile', 'value' => 'OEM R1'],
                ['label' => 'Switch Stem', 'value' => 'Cherry MX Cross'],
            ],
            'is_active' => true,
        ])->assertOk();

        $slug = (string) $createRes->json('product.slug');
        $productId = (int) $createRes->json('product.id');

        $this->assertFalse((bool) $createRes->json('product.has_scales'));
        $this->assertNull($createRes->json('product.compare_price'));
        $this->assertNull($createRes->json('product.compare_price_inr'));
        $this->assertCount(2, $createRes->json('product.custom_fields'));
        $this->assertSame('Standard', $createRes->json('product.variations.0.scale'));

        $publicRes = $this->getJson("/api/products/{$slug}")->assertOk();
        $this->assertFalse((bool) $publicRes->json('product.has_scales'));
        $this->assertSame('Keycap Profile', $publicRes->json('product.custom_fields.0.label'));
        $this->assertSame('OEM R1', $publicRes->json('product.custom_fields.0.value'));
        $this->assertEquals(24000.0, (float) $publicRes->json('product.price_inr'));

        // Even with non-round FX rate (92.9513), INR checkout quote keeps exact 24000.00 INR item total (not 24000.03)
        $quoteRes = $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $productId, 'qty' => 1]],
            'display_currency' => 'INR',
        ])->assertOk();

        $this->assertEquals(24000.0, (float) $quoteRes->json('quote.display_total'));
        $this->assertEquals(24000.0, (float) $quoteRes->json('quote.subtotal_inr'));
    }
}
