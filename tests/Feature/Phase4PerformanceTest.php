<?php

namespace Tests\Feature;

use App\Jobs\IncrementProductViewJob;
use App\Models\Product;
use App\Models\User;
use App\Support\CatalogCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase4PerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_cache_invalidates_on_product_save_and_sets_public_etag_headers(): void
    {
        $product = Product::create([
            'name' => 'Initial Cached Statue',
            'slug' => 'initial-cached-statue',
            'short_description' => 'Initial short desc',
            'description' => 'Full description omitted from home list.',
            'price' => 4500.00,
            'sku' => 'PKL-P4-1',
            'stock_qty' => 4,
            'is_active' => true,
            'is_featured' => true,
        ]);

        $vBefore = CatalogCache::version();

        $first = $this->getJson('/api/home');
        $first->assertOk()
            ->assertJsonPath('featuredProducts.0.name', 'Initial Cached Statue');

        // Public Cache-Control & ETag present
        $cacheControl = (string) $first->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=60', $cacheControl);

        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        // If-None-Match returns 304 Not Modified
        $notModified = $this->withHeaders(['If-None-Match' => $etag])->getJson('/api/home');
        $notModified->assertStatus(304);

        // Updating product bumps version and refreshes payload
        $product->update(['name' => 'Updated Cached Statue']);
        $this->assertGreaterThan($vBefore, CatalogCache::version());

        $second = $this->getJson('/api/home');
        $second->assertOk()
            ->assertJsonPath('featuredProducts.0.name', 'Updated Cached Statue');

        // Trimmed payload: description excluded from /api/home items
        $this->assertArrayNotHasKey('description', $second->json('featuredProducts.0'));
    }

    public function test_private_endpoints_emit_no_store_cache_control(): void
    {
        $user = User::create([
            'name' => 'Private Header User',
            'email' => 'priv-p4@example.com',
            'password' => Hash::make('StrongPass#2026!'),
        ]);
        Sanctum::actingAs($user, ['customer'], 'sanctum');

        $resp = $this->getJson('/api/account/orders');
        $resp->assertOk();

        $cc = (string) $resp->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cc);
        $this->assertStringContainsString('private', $cc);
    }

    public function test_product_view_uses_queued_job_instead_of_get_write(): void
    {
        Queue::fake();

        $product = Product::create([
            'name' => 'View Count Statue',
            'slug' => 'view-count-statue',
            'short_description' => 'Short',
            'description' => 'Full detail body.',
            'price' => 3500.00,
            'sku' => 'PKL-VIEW-1',
            'stock_qty' => 2,
            'is_active' => true,
        ]);

        // GET includes description on single product route and does not increment view_count
        $detail = $this->getJson('/api/products/view-count-statue');
        $detail->assertOk()
            ->assertJsonPath('product.description', 'Full detail body.');
        $this->assertSame(0, (int) $product->fresh()->view_count);

        // POST dispatches queued view increment job
        $this->postJson('/api/products/view-count-statue/view')->assertOk();
        Queue::assertPushed(IncrementProductViewJob::class, fn ($job) => $job->slug === 'view-count-statue');

        // Executing job directly increments DB count
        (new IncrementProductViewJob('view-count-statue'))->handle();
        $this->assertSame(1, (int) $product->fresh()->view_count);
    }

    public function test_product_model_accessors_do_not_trigger_extra_queries(): void
    {
        $product = Product::create([
            'name' => 'No N1 Statue',
            'slug' => 'no-n1-statue',
            'short_description' => 'Short',
            'description' => 'Long',
            'price' => 2999.00,
            'sku' => 'PKL-NN1',
            'stock_qty' => 3,
            'is_active' => true,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $avg = $product->average_rating;
        $img = $product->primary_image_url;

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(5.0, $avg);
        $this->assertNull($img);
        $this->assertCount(0, $queries);
    }

    public function test_public_cacheable_catalog_routes_do_not_emit_set_cookie_even_with_stateful_origin(): void
    {
        config(['sanctum.stateful' => ['localhost:5173', 'localhost', '127.0.0.1']]);

        Product::create([
            'name' => 'Cookie Check Statue',
            'slug' => 'cookie-check-statue',
            'short_description' => 'Short',
            'description' => 'Full detail body.',
            'price' => 3500.00,
            'sku' => 'PKL-COOK-1',
            'stock_qty' => 2,
            'is_active' => true,
        ]);

        $statefulHeaders = [
            'Origin' => 'http://localhost:5173',
            'Referer' => 'http://localhost:5173/shop',
        ];

        foreach ([
            '/api/home',
            '/api/products',
            '/api/products/cookie-check-statue',
            '/api/series',
            '/api/categories',
        ] as $uri) {
            $resp = $this->withHeaders($statefulHeaders)->getJson($uri);
            $resp->assertOk();
            $this->assertStringContainsString('public', (string) $resp->headers->get('Cache-Control'), "Expected public cache-control on {$uri}");
            $this->assertFalse($resp->headers->has('Set-Cookie'), "Unexpected Set-Cookie header on {$uri}");
            $this->assertCount(0, $resp->headers->getCookies(), "Expected zero cookies on {$uri}");
        }

        // Sanctum CSRF endpoint with the same Origin/Referer still emits stateful cookies cleanly.
        $csrf = $this->withHeaders($statefulHeaders)->getJson('/sanctum/csrf-cookie');
        $csrf->assertNoContent();
        $this->assertNotEmpty($csrf->headers->getCookies());
    }
}
