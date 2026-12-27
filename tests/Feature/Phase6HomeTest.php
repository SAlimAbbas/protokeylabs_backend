<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Faq;
use App\Models\HomeSection;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductTag;
use App\Models\Review;
use App\Models\Series;
use App\Models\User;
use App\Services\CloudinaryService;
use App\Support\CatalogCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase6HomeTest extends TestCase
{
    use RefreshDatabase;

    protected function makeAdmin(): AdminUser
    {
        return AdminUser::create([
            'name' => 'Phase 6 Admin',
            'email' => 'p6-admin-' . uniqid() . '@protokeylabs.test',
            'password' => Hash::make('AdminPass#2026!'),
            'is_super_admin' => true,
        ]);
    }

    protected function makeCustomer(): User
    {
        return User::create([
            'name' => 'Phase 6 Customer',
            'email' => 'p6-cust-' . uniqid() . '@example.com',
            'password' => Hash::make('CustomerPass#2026!'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    public function test_banner_max_5_enforced_on_create_update_and_activation(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $resp = $this->postJson('/api/admin/banners', [
                'title' => "Hero Banner {$i}",
                'desktop_image' => "https://cdn.example.com/d{$i}.jpg",
                'mobile_image' => "https://cdn.example.com/m{$i}.jpg",
                'link_type' => 'none',
                'is_active' => true,
            ]);
            $resp->assertStatus(201);
            $ids[] = $resp->json('banner.id');
        }

        // 6th active banner fails with 422
        $sixthActive = $this->postJson('/api/admin/banners', [
            'title' => 'Hero Banner 6',
            'desktop_image' => 'https://cdn.example.com/d6.jpg',
            'mobile_image' => 'https://cdn.example.com/m6.jpg',
            'link_type' => 'none',
            'is_active' => true,
        ]);
        $sixthActive->assertStatus(422)->assertJsonValidationErrors('is_active');

        // 6th inactive banner succeeds
        $sixthDraft = $this->postJson('/api/admin/banners', [
            'title' => 'Hero Banner 6 Draft',
            'desktop_image' => 'https://cdn.example.com/d6.jpg',
            'mobile_image' => 'https://cdn.example.com/m6.jpg',
            'link_type' => 'none',
            'is_active' => false,
        ]);
        $sixthDraft->assertStatus(201);
        $draftId = $sixthDraft->json('banner.id');

        // Activating the 6th while 5 remain active fails with 422
        $this->putJson("/api/admin/banners/{$draftId}", ['is_active' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');

        // Deactivate first banner, then activating 6th succeeds
        $this->putJson("/api/admin/banners/{$ids[0]}", ['is_active' => false])->assertOk();
        $this->putJson("/api/admin/banners/{$draftId}", ['is_active' => true])->assertOk();
    }

    public function test_banner_link_validation_rejects_unsafe_schemes_and_accepts_safe_urls(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        foreach ([
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            '//evil.test/phish',
            'http://insecure.test/banner',
            "https://example.com/\nbad",
        ] as $badUrl) {
            $this->postJson('/api/admin/banners', [
                'title' => 'Unsafe Link Banner',
                'desktop_image' => 'https://cdn.example.com/d.jpg',
                'mobile_image' => 'https://cdn.example.com/m.jpg',
                'link_type' => 'url',
                'link_url' => $badUrl,
                'is_active' => false,
            ])->assertStatus(422)->assertJsonValidationErrors('link_url');
        }

        // Accepts https:// and internal /shop
        $this->postJson('/api/admin/banners', [
            'title' => 'Safe HTTPS Banner',
            'desktop_image' => 'https://cdn.example.com/d1.jpg',
            'mobile_image' => 'https://cdn.example.com/m1.jpg',
            'link_type' => 'url',
            'link_url' => 'https://protokeylab.com/release',
            'open_in_new_tab' => true,
            'is_active' => true,
        ])->assertStatus(201);

        $this->postJson('/api/admin/banners', [
            'title' => 'Safe Relative Banner',
            'desktop_image' => 'https://cdn.example.com/d2.jpg',
            'mobile_image' => 'https://cdn.example.com/m2.jpg',
            'link_type' => 'url',
            'link_url' => '/shop',
            'is_active' => true,
        ])->assertStatus(201);

        $home = $this->getJson('/api/home')->assertOk();
        $this->assertSame('https://protokeylab.com/release', $home->json('banners.0.href'));
        $this->assertTrue($home->json('banners.0.external'));
        $this->assertSame('/shop', $home->json('banners.1.href'));
        $this->assertFalse($home->json('banners.1.external'));
    }

    public function test_banner_scheduling_hides_expired_and_future_and_inactive_banners(): void
    {
        Banner::create([
            'title' => 'Current Live',
            'desktop_image' => 'https://cdn.example.com/live-d.jpg',
            'mobile_image' => 'https://cdn.example.com/live-m.jpg',
            'link_type' => 'none',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDay(),
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Banner::create([
            'title' => 'Expired Banner',
            'desktop_image' => 'https://cdn.example.com/exp-d.jpg',
            'mobile_image' => 'https://cdn.example.com/exp-m.jpg',
            'link_type' => 'none',
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->subMinute(),
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Banner::create([
            'title' => 'Future Banner',
            'desktop_image' => 'https://cdn.example.com/fut-d.jpg',
            'mobile_image' => 'https://cdn.example.com/fut-m.jpg',
            'link_type' => 'none',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addDays(2),
            'is_active' => true,
            'sort_order' => 3,
        ]);

        Banner::create([
            'title' => 'Inactive Banner',
            'desktop_image' => 'https://cdn.example.com/in-d.jpg',
            'mobile_image' => 'https://cdn.example.com/in-m.jpg',
            'link_type' => 'none',
            'is_active' => false,
            'sort_order' => 4,
        ]);

        $home = $this->getJson('/api/home')->assertOk();
        $titles = collect($home->json('banners'))->pluck('title')->all();
        $this->assertSame(['Current Live'], $titles);
    }

    public function test_collection_types_resolve_products_and_omit_empty_sections_from_home(): void
    {
        $series = Series::create(['name' => 'Demon Slayer', 'slug' => 'demon-slayer', 'is_active' => true, 'sort_order' => 1]);
        $category = Category::create(['name' => 'Scale Statues', 'slug' => 'scale-statues', 'is_active' => true, 'sort_order' => 1]);
        $tag = ProductTag::create(['name' => 'Limited Edition', 'slug' => 'limited-edition']);

        $p1 = Product::create([
            'name' => 'Featured Alpha',
            'slug' => 'featured-alpha',
            'short_description' => 'Short',
            'description' => 'Desc',
            'series_id' => $series->id,
            'category_id' => $category->id,
            'price' => 100.00,
            'sku' => 'PKL-C1',
            'stock_qty' => 5,
            'is_active' => true,
            'is_featured' => true,
            'is_new_arrival' => false,
            'sort_order' => 1,
        ]);

        $p2 = Product::create([
            'name' => 'Sale NewArrival Beta',
            'slug' => 'sale-beta',
            'short_description' => 'Short',
            'description' => 'Desc',
            'series_id' => $series->id,
            'price' => 80.00,
            'compare_price' => 120.00,
            'sku' => 'PKL-C2',
            'stock_qty' => 4,
            'is_active' => true,
            'is_featured' => false,
            'is_new_arrival' => true,
            'sort_order' => 2,
        ]);

        Product::create([
            'name' => 'Hidden Draft Gamma',
            'slug' => 'hidden-gamma',
            'short_description' => 'Short',
            'description' => 'Desc',
            'series_id' => $series->id,
            'price' => 90.00,
            'sku' => 'PKL-C3',
            'stock_qty' => 4,
            'is_active' => false,
            'is_featured' => true,
            'is_new_arrival' => true,
        ]);

        $p2->tags()->attach($tag->id);

        $manualCol = Collection::create(['name' => 'Manual Picks', 'slug' => 'manual-picks', 'type' => 'manual', 'is_active' => true]);
        $manualCol->products()->sync([$p2->id => ['position' => 1], $p1->id => ['position' => 2]]);

        $seriesCol = Collection::create(['name' => 'Series Picks', 'slug' => 'series-picks', 'type' => 'series', 'source_id' => $series->id, 'is_active' => true]);
        $catCol = Collection::create(['name' => 'Category Picks', 'slug' => 'cat-picks', 'type' => 'category', 'source_id' => $category->id, 'is_active' => true]);
        $tagCol = Collection::create(['name' => 'Tag Picks', 'slug' => 'tag-picks', 'type' => 'tag', 'source_id' => $tag->id, 'is_active' => true]);
        $saleCol = Collection::create(['name' => 'Sale Drops', 'slug' => 'sale-drops', 'type' => 'rule', 'rule' => 'sale', 'is_active' => true]);
        $newCol = Collection::create(['name' => 'New Drops', 'slug' => 'new-drops', 'type' => 'rule', 'rule' => 'new_arrivals', 'is_active' => true]);
        $bestCol = Collection::create(['name' => 'Best Sellers', 'slug' => 'best-sellers', 'type' => 'rule', 'rule' => 'bestsellers', 'is_active' => true]);
        $emptyCol = Collection::create(['name' => 'Empty Custom', 'slug' => 'empty-custom', 'type' => 'manual', 'is_active' => true]);

        // Manual order is p2 then p1
        $this->assertSame(['sale-beta', 'featured-alpha'], collect($this->getJson('/api/collections/manual-picks')->assertOk()->json('products.data'))->pluck('slug')->all());
        $this->assertSame(['featured-alpha', 'sale-beta'], collect($this->getJson('/api/collections/series-picks')->assertOk()->json('products.data'))->pluck('slug')->all());
        $this->assertSame(['featured-alpha'], collect($this->getJson('/api/collections/cat-picks')->assertOk()->json('products.data'))->pluck('slug')->all());
        $this->assertSame(['sale-beta'], collect($this->getJson('/api/collections/tag-picks')->assertOk()->json('products.data'))->pluck('slug')->all());
        $this->assertSame(['sale-beta'], collect($this->getJson('/api/collections/sale-drops')->assertOk()->json('products.data'))->pluck('slug')->all());
        $this->assertSame(['sale-beta'], collect($this->getJson('/api/collections/new-drops')->assertOk()->json('products.data'))->pluck('slug')->all());

        // Bestsellers falls back to featured when no paid orders in 90 days
        $this->assertSame(['featured-alpha'], collect($this->getJson('/api/collections/best-sellers')->assertOk()->json('products.data'))->pluck('slug')->all());

        // Record a paid order for p2 within last 90 days -> bestsellers returns p2
        $customer = $this->makeCustomer();
        $order = Order::create([
            'order_number' => 'PKL-BS-1',
            'user_id' => $customer->id,
            'status' => 'confirmed',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'subtotal' => 240,
            'discount_amount' => 0,
            'shipping_fee' => 0,
            'cod_charge' => 0,
            'total' => 240,
            'shipping_name' => 'Buyer',
            'shipping_phone' => '9999999999',
            'shipping_address_line1' => 'Lane 1',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
        ]);
        $order->items()->create([
            'product_id' => $p2->id,
            'product_name' => $p2->name,
            'product_image' => '/images/logo.png',
            'product_sku' => $p2->sku,
            'price' => $p2->price,
            'qty' => 3,
            'subtotal' => 240,
        ]);
        CatalogCache::bump();
        $this->assertSame(['sale-beta'], collect($this->getJson('/api/collections/best-sellers')->assertOk()->json('products.data'))->pluck('slug')->all());

        // Empty collection section + testimonials (< 3) omitted from /api/home
        HomeSection::create([
            'type' => 'product_grid',
            'title' => 'Empty Section',
            'collection_id' => $emptyCol->id,
            'is_active' => true,
            'sort_order' => 20,
        ]);
        HomeSection::create([
            'type' => 'testimonials',
            'title' => 'Collector Reviews',
            'is_active' => true,
            'sort_order' => 21,
        ]);
        CatalogCache::bump();

        $home = $this->getJson('/api/home')->assertOk();
        $sectionTypes = collect($home->json('sections'))->pluck('type')->all();
        $this->assertNotContains('product_grid', $sectionTypes);
        $this->assertNotContains('testimonials', $sectionTypes);

        // Blocking collection delete when used by home section
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');
        $this->deleteJson("/api/admin/collections/{$emptyCol->id}")->assertStatus(422);
    }

    public function test_admin_only_guards_on_all_phase6_endpoints(): void
    {
        $admin = $this->makeAdmin();
        $customer = $this->makeCustomer();

        $banner = Banner::create([
            'title' => 'Protected',
            'desktop_image' => 'https://cdn.example.com/d.jpg',
            'mobile_image' => 'https://cdn.example.com/m.jpg',
            'link_type' => 'none',
            'is_active' => true,
        ]);
        $collection = Collection::create(['name' => 'Col', 'slug' => 'col', 'type' => 'rule', 'rule' => 'featured']);
        $faq = Faq::create(['question' => 'Q?', 'answer' => 'A.', 'is_active' => true]);
        $section = HomeSection::where('type', 'series_strip')->first();

        $endpoints = [
            ['GET', '/api/admin/banners', []],
            ['POST', '/api/admin/banners', ['title' => 'X', 'desktop_image' => '/a.jpg', 'mobile_image' => '/b.jpg', 'link_type' => 'none']],
            ['PUT', "/api/admin/banners/{$banner->id}", ['title' => 'Y']],
            ['DELETE', "/api/admin/banners/{$banner->id}", []],
            ['POST', '/api/admin/banners/reorder', ['ordered_ids' => [$banner->id]]],
            ['POST', '/api/admin/banners/upload', []],
            ['GET', '/api/admin/collections', []],
            ['GET', "/api/admin/collections/{$collection->id}", []],
            ['POST', '/api/admin/collections', ['name' => 'C2', 'type' => 'rule', 'rule' => 'featured']],
            ['PUT', "/api/admin/collections/{$collection->id}", ['name' => 'Col2', 'type' => 'rule', 'rule' => 'featured']],
            ['DELETE', "/api/admin/collections/{$collection->id}", []],
            ['GET', '/api/admin/home-sections', []],
            ['POST', '/api/admin/home-sections', ['type' => 'usp_strip', 'config' => ['items' => [['title' => 'A'], ['title' => 'B'], ['title' => 'C']]]]],
            ['PUT', "/api/admin/home-sections/{$section->id}", ['title' => 'S2']],
            ['DELETE', "/api/admin/home-sections/{$section->id}", []],
            ['POST', '/api/admin/home-sections/reorder', ['ordered_ids' => [$section->id]]],
            ['GET', '/api/admin/faqs', []],
            ['POST', '/api/admin/faqs', ['question' => 'Q2', 'answer' => 'A2']],
            ['PUT', "/api/admin/faqs/{$faq->id}", ['question' => 'Q3', 'answer' => 'A3']],
            ['DELETE', "/api/admin/faqs/{$faq->id}", []],
        ];

        // Guest -> 401
        foreach ($endpoints as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload)->assertStatus(401);
        }

        // Customer -> 403
        Sanctum::actingAs($customer, ['customer'], 'sanctum');
        foreach ($endpoints as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload)->assertStatus(403);
        }
    }

    public function test_reorder_validates_ids_and_is_atomic(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $b1 = Banner::create(['title' => 'B1', 'desktop_image' => '/d1.jpg', 'mobile_image' => '/m1.jpg', 'link_type' => 'none', 'sort_order' => 1]);
        $b2 = Banner::create(['title' => 'B2', 'desktop_image' => '/d2.jpg', 'mobile_image' => '/m2.jpg', 'link_type' => 'none', 'sort_order' => 2]);

        // Invalid ID rejected cleanly without mutating sort_order
        $this->postJson('/api/admin/banners/reorder', ['ordered_ids' => [$b2->id, 999999]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ordered_ids');
        $this->assertSame(1, $b1->fresh()->sort_order);

        // Valid reorder persists and reflects on /api/home
        $this->postJson('/api/admin/banners/reorder', ['ordered_ids' => [$b2->id, $b1->id]])->assertOk();
        $this->assertSame(1, $b2->fresh()->sort_order);
        $this->assertSame(2, $b1->fresh()->sort_order);

        // Moving banner_hero out of position 0 rejected
        $hero = HomeSection::where('type', 'banner_hero')->first();
        $series = HomeSection::where('type', 'series_strip')->first();
        $this->postJson('/api/admin/home-sections/reorder', ['ordered_ids' => [$series->id, $hero->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('ordered_ids');
    }

    public function test_cache_bump_on_banner_edit_and_stateless_collection_route(): void
    {
        config(['sanctum.stateful' => ['localhost:5173', 'localhost', '127.0.0.1']]);

        $banner = Banner::create([
            'title' => 'Original Banner Alt',
            'desktop_image' => '/d.jpg',
            'mobile_image' => '/m.jpg',
            'link_type' => 'none',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $firstHome = $this->getJson('/api/home')->assertOk();
        $this->assertSame('Original Banner Alt', $firstHome->json('banners.0.alt'));

        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');
        $vBefore = CatalogCache::version();

        $this->putJson("/api/admin/banners/{$banner->id}", ['title' => 'Updated Banner Alt'])->assertOk();
        $this->assertGreaterThan($vBefore, CatalogCache::version());

        $secondHome = $this->getJson('/api/home')->assertOk();
        $this->assertSame('Updated Banner Alt', $secondHome->json('banners.0.alt'));

        // Public /api/collections/{slug} emits public cache-control and zero cookies even with stateful headers
        $statefulHeaders = ['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'];
        $colResp = $this->withHeaders($statefulHeaders)->getJson('/api/collections/featured');
        $colResp->assertOk();
        $this->assertStringContainsString('public', (string) $colResp->headers->get('Cache-Control'));
        $this->assertFalse($colResp->headers->has('Set-Cookie'));
        $this->assertCount(0, $colResp->headers->getCookies());
    }

    public function test_home_query_count_bounded_with_5_sections_and_cards_limit_to_6_images(): void
    {
        $series = Series::create(['name' => 'JJK', 'slug' => 'jjk', 'is_active' => true, 'sort_order' => 1]);
        $product = Product::create([
            'name' => 'Multi Image Figure',
            'slug' => 'multi-image-figure',
            'short_description' => 'Short',
            'description' => 'Desc',
            'series_id' => $series->id,
            'price' => 149.99,
            'sku' => 'PKL-MI-1',
            'stock_qty' => 8,
            'is_active' => true,
            'is_featured' => true,
        ]);

        // 8 images + 1 video: card payload must return only 6 still images with primary first
        for ($i = 1; $i <= 8; $i++) {
            ProductImage::create([
                'product_id' => $product->id,
                'url' => "https://cdn.example.com/img-{$i}.jpg",
                'media_type' => 'image',
                'is_primary' => $i === 8,
                'sort_order' => $i,
            ]);
        }
        ProductImage::create([
            'product_id' => $product->id,
            'url' => 'https://cdn.example.com/turntable.mp4',
            'media_type' => 'video',
            'is_primary' => false,
            'sort_order' => 9,
        ]);

        Banner::create([
            'title' => 'Hero Showcase',
            'desktop_image' => '/d.jpg',
            'mobile_image' => '/m.jpg',
            'link_type' => 'collection',
            'link_target' => 'featured',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $c1 = Collection::create(['name' => 'Col One', 'slug' => 'col-one', 'type' => 'rule', 'rule' => 'featured', 'is_active' => true]);
        $c2 = Collection::create(['name' => 'Col Two', 'slug' => 'col-two', 'type' => 'series', 'source_id' => $series->id, 'is_active' => true]);
        $c3 = Collection::create(['name' => 'Col Three', 'slug' => 'col-three', 'type' => 'manual', 'is_active' => true]);
        $c3->products()->attach($product->id, ['position' => 1]);

        HomeSection::create([
            'type' => 'collection_tiles',
            'title' => 'Browse collections',
            'config' => ['collection_ids' => [$c1->id, $c2->id, $c3->id]],
            'is_active' => true,
            'sort_order' => 5,
        ]);

        // 3 verified approved reviews (with real delivered orders) so testimonials section renders
        for ($r = 1; $r <= 3; $r++) {
            $u = $this->makeCustomer();
            $ord = Order::create([
                'order_number' => "PKL-REV-{$r}",
                'user_id' => $u->id,
                'status' => 'delivered',
                'payment_method' => 'cod',
                'payment_status' => 'paid',
                'subtotal' => 149.99,
                'discount_amount' => 0,
                'shipping_fee' => 0,
                'cod_charge' => 0,
                'total' => 149.99,
                'shipping_name' => $u->name,
                'shipping_phone' => '9999999999',
                'shipping_address_line1' => 'Lane 1',
                'shipping_city' => 'Kanpur',
                'shipping_state' => 'UP',
                'shipping_pincode' => '208001',
                'shipping_country' => 'India',
            ]);
            Review::create([
                'product_id' => $product->id,
                'user_id' => $u->id,
                'order_id' => $ord->id,
                'rating' => 5,
                'title' => "Review {$r}",
                'body' => 'Great paintwork.',
                'is_approved' => true,
            ]);
        }
        // Unverified (no order) approved review must be excluded from testimonials
        $unverifiedBuyer = $this->makeCustomer();
        Review::create([
            'product_id' => $product->id,
            'user_id' => $unverifiedBuyer->id,
            'order_id' => null,
            'rating' => 5,
            'title' => 'Should Not Appear',
            'body' => 'No verified order.',
            'is_approved' => true,
        ]);
        HomeSection::create(['type' => 'testimonials', 'title' => 'Collector reviews', 'is_active' => true, 'sort_order' => 6]);

        Faq::create(['question' => 'Shipping time?', 'answer' => '2-3 days.', 'is_active' => true, 'sort_order' => 1]);
        HomeSection::create(['type' => 'faq', 'title' => 'Questions', 'is_active' => true, 'sort_order' => 7]);

        Cache::flush();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $resp = $this->getJson('/api/home')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(26, count($queries), 'Expected bounded query count on uncached /api/home with multiple sections');
        $types = collect($resp->json('sections'))->pluck('type')->all();
        $this->assertContains('testimonials', $types);
        $this->assertContains('faq', $types);
        $this->assertContains('collection_tiles', $types);
        $testimonialsSec = collect($resp->json('sections'))->firstWhere('type', 'testimonials');
        $this->assertCount(3, $testimonialsSec['reviews']);

        $cardImages = $resp->json('featuredProducts.0.images');
        $this->assertCount(6, $cardImages);
        $this->assertSame('https://cdn.example.com/img-8.jpg', $cardImages[0]['url']);
        $this->assertNotContains('https://cdn.example.com/turntable.mp4', collect($cardImages)->pluck('url')->all());
    }

    public function test_banner_upload_validates_mime_and_min_width(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        // Narrow desktop image rejected (< 1200px)
        $tooNarrow = UploadedFile::fake()->image('small.jpg', 400, 200);
        $this->post('/api/admin/banners/upload', [
            'variant' => 'desktop',
            'file' => $tooNarrow,
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('file');

        // Non-image file rejected
        $badMime = UploadedFile::fake()->create('clip.mp4', 100, 'video/mp4');
        $this->post('/api/admin/banners/upload', [
            'variant' => 'desktop',
            'file' => $badMime,
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_banner_upload_passes_valid_image_through_cloudinary_service(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $mock = $this->createMock(CloudinaryService::class);
        $mock->expects($this->once())
            ->method('uploadMedia')
            ->willReturn([
                'success' => true,
                'url' => 'https://res.cloudinary.com/demo/image/upload/v1/banner.jpg',
                'media_type' => 'image',
            ]);
        $this->app->instance(CloudinaryService::class, $mock);

        $validDesktop = UploadedFile::fake()->image('desktop.jpg', 1920, 720);
        $this->post('/api/admin/banners/upload', [
            'variant' => 'desktop',
            'file' => $validDesktop,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('url', 'https://res.cloudinary.com/demo/image/upload/v1/banner.jpg')
            ->assertJsonPath('width', 1920);
    }

    public function test_rich_text_html_sanitized_and_materials_and_finish_resolved(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $this->postJson('/api/admin/settings', [
            'materials_and_finish' => '<ul><li>Studio 8K resin<script>alert(1)</script></li></ul><p onclick="evil()">Finish note</p>',
        ])->assertOk();

        $prodRes = $this->postJson('/api/admin/products', [
            'name' => 'Goku Ultra',
            'price' => 450,
            'short_description' => 'Hand-painted 1/6 statue',
            'description' => '<p><strong>Sculpted</strong> cleanly</p><script>steal()</script><a href="javascript:alert(1)">bad</a><a href="https://protokeylab.com/guide">guide</a>',
            'stock_qty' => 4,
            'is_active' => true,
        ])->assertOk();

        $slug = $prodRes->json('product.slug');
        $prodId = $prodRes->json('product.id');

        $detail = $this->getJson("/api/products/{$slug}")->assertOk();
        $desc = (string) $detail->json('product.description');
        $defaultMat = (string) $detail->json('default_materials_and_finish');

        $this->assertStringNotContainsString('<script', $desc);
        $this->assertStringNotContainsString('javascript:', $desc);
        $this->assertStringContainsString('<strong>Sculpted</strong>', $desc);
        $this->assertStringContainsString('href="https://protokeylab.com/guide"', $desc);
        $this->assertStringNotContainsString('<script', $defaultMat);
        $this->assertStringNotContainsString('onclick', $defaultMat);
        $this->assertStringContainsString('<li>Studio 8K resin</li>', $defaultMat);

        $this->putJson("/api/admin/products/{$prodId}", [
            'name' => 'Goku Ultra',
            'price' => 450,
            'short_description' => 'Hand-painted 1/6 statue',
            'description' => '<p><strong>Sculpted</strong> cleanly</p>',
            'materials_and_finish' => '<ul><li>Custom metallic bronze patina</li></ul><iframe src="https://evil.test"></iframe>',
            'stock_qty' => 4,
            'is_active' => true,
        ])->assertOk();

        $updatedDetail = $this->getJson("/api/products/{$slug}")->assertOk();
        $customMat = (string) $updatedDetail->json('product.materials_and_finish');
        $this->assertStringContainsString('Custom metallic bronze patina', $customMat);
        $this->assertStringNotContainsString('<iframe', $customMat);
    }

    public function test_admin_can_create_and_update_series(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $createRes = $this->postJson('/api/admin/series', [
            'name' => 'Chainsaw Man',
            'accent_color' => '#E5605A',
            'cover_image' => 'https://res.cloudinary.com/demo/image/upload/v1/series/csm.jpg',
            'description' => '<p>Pochita sculpts</p><script>evil()</script>',
            'is_active' => true,
            'sort_order' => 3,
        ])->assertCreated();

        $seriesId = $createRes->json('series.id');
        $this->assertSame('chainsaw-man', $createRes->json('series.slug'));

        $this->putJson("/api/admin/series/{$seriesId}", [
            'name' => 'Chainsaw Man Deluxe',
            'slug' => 'chainsaw-man-deluxe',
            'accent_color' => '#E8A03A',
            'cover_image' => 'https://res.cloudinary.com/demo/image/upload/v1/series/csm-v2.jpg',
            'description' => '<p>Updated line</p>',
            'is_active' => false,
            'sort_order' => 1,
        ])
            ->assertOk()
            ->assertJsonPath('series.name', 'Chainsaw Man Deluxe')
            ->assertJsonPath('series.slug', 'chainsaw-man-deluxe')
            ->assertJsonPath('series.accent_color', '#E8A03A')
            ->assertJsonPath('series.is_active', false);

        $this->putJson("/api/admin/series/{$seriesId}", [
            'name' => 'Bad Cover',
            'accent_color' => '#E8A03A',
            'cover_image' => 'javascript:alert(1)',
        ])->assertUnprocessable();
    }
}
