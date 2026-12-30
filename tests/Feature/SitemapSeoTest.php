<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Collection;
use App\Models\Product;
use App\Models\Series;
use App\Services\CloudinaryService;
use App\Services\SeoSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SitemapSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_xml_is_valid_and_includes_only_active_public_entries(): void
    {
        Cache::forget('seo.sitemap.xml');
        config(['app.url' => 'https://protokeylabs.com']);

        $activeSeries = Series::create([
            'name' => 'Jujutsu Kaisen',
            'slug' => 'jujutsu-kaisen',
            'is_active' => true,
        ]);

        Product::create([
            'name' => 'Active Figure',
            'slug' => 'active-figure',
            'price' => 120.00,
            'price_inr' => 10000.00,
            'short_description' => 'Active figure.',
            'description' => '<p>Active.</p>',
            'stock_qty' => 2,
            'is_active' => true,
            'series_id' => $activeSeries->id,
        ]);

        Product::create([
            'name' => 'Hidden Figure',
            'slug' => 'hidden-figure',
            'price' => 90.00,
            'price_inr' => 7500.00,
            'short_description' => 'Hidden figure.',
            'description' => '<p>Hidden.</p>',
            'stock_qty' => 1,
            'is_active' => false,
        ]);

        Collection::create([
            'name' => 'Featured Drops',
            'slug' => 'featured-drops',
            'type' => 'manual',
            'is_active' => true,
        ]);

        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));

        $body = $response->getContent();
        $this->assertIsString($body);
        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, 'sitemap.xml must be valid XML');
        $this->assertSame('urlset', $xml->getName());

        $this->assertStringContainsString('https://protokeylabs.com/', $body);
        $this->assertStringContainsString('https://protokeylabs.com/shop/active-figure', $body);
        $this->assertStringContainsString('https://protokeylabs.com/collections/featured-drops', $body);
        $this->assertStringContainsString('https://protokeylabs.com/shop?series=jujutsu-kaisen', $body);
        $this->assertStringNotContainsString('hidden-figure', $body);
    }

    public function test_admin_can_manage_seo_settings_upload_assets_and_sync_index_html(): void
    {
        $admin = AdminUser::create([
            'name' => 'SEO Admin',
            'email' => 'seo-admin@protokeylabs.com',
            'password' => Hash::make('VeryStrongPass#2026!'),
            'is_super_admin' => true,
        ]);
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $this->getJson('/api/admin/settings')
            ->assertOk()
            ->assertJsonPath('settings.seo_twitter_card', 'summary_large_image')
            ->assertJsonPath('settings.seo_favicon_url', '/favicon.svg');

        // Reject unsafe javascript: URL
        $this->postJson('/api/admin/settings', [
            'seo_og_image' => 'javascript:alert(1)',
        ])->assertStatus(422);

        $this->postJson('/api/admin/settings', [
            'seo_title' => 'Custom SEO Title — ProtoKeyLabs',
            'seo_description' => 'Hand-painted limited resin figures.',
            'seo_keywords' => 'resin figures, anime statues',
            'seo_canonical_url' => 'https://protokeylabs.com',
            'seo_og_title' => 'Custom OG Title',
            'seo_og_description' => 'Custom OG Description',
            'seo_og_image' => 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/seo/og.png',
            'seo_og_image_alt' => 'Custom OG Banner',
            'seo_twitter_card' => 'summary_large_image',
            'seo_twitter_handle' => '@protokeylabs',
            'seo_favicon_url' => 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/seo/fav.png',
            'seo_google_site_verification' => 'abc123_VERIFY-tag',
            'seo_robots_index' => true,
        ])->assertOk();

        // /api/home exposes SEO settings without watermarking protokeylabs/seo URLs
        $this->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('settings.seo.title', 'Custom SEO Title — ProtoKeyLabs')
            ->assertJsonPath('settings.seo.og_title', 'Custom OG Title')
            ->assertJsonPath('settings.seo.og_image', 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/seo/og.png')
            ->assertJsonPath('settings.seo.favicon_url', 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/seo/fav.png')
            ->assertJsonPath('settings.seo.twitter_handle', '@protokeylabs');

        // Mocked Cloudinary upload saves og_image and favicon
        $mockCloud = $this->createMock(CloudinaryService::class);
        $mockCloud->method('isConfigured')->willReturn(true);
        $mockCloud->method('applyWatermarkToUrl')->willReturnCallback(fn (?string $u) => $u);
        $mockCloud->expects($this->exactly(2))
            ->method('uploadSeoAsset')
            ->willReturnOnConsecutiveCalls(
                ['success' => true, 'url' => 'https://res.cloudinary.com/demo/image/upload/v2/protokeylabs/seo/new-og.png', 'public_id' => 'protokeylabs/seo/new-og'],
                ['success' => true, 'url' => 'https://res.cloudinary.com/demo/image/upload/v2/protokeylabs/seo/new-fav.png', 'public_id' => 'protokeylabs/seo/new-fav'],
            );
        $this->app->instance(CloudinaryService::class, $mockCloud);

        $this->post('/api/admin/media/seo-asset', [
            'kind' => 'og_image',
            'file' => UploadedFile::fake()->image('og.png', 1200, 630),
        ])->assertOk()
            ->assertJsonPath('setting_key', 'seo_og_image')
            ->assertJsonPath('url', 'https://res.cloudinary.com/demo/image/upload/v2/protokeylabs/seo/new-og.png');

        $this->post('/api/admin/media/seo-asset', [
            'kind' => 'favicon',
            'file' => UploadedFile::fake()->image('fav.png', 512, 512),
        ])->assertOk()
            ->assertJsonPath('setting_key', 'seo_favicon_url')
            ->assertJsonPath('url', 'https://res.cloudinary.com/demo/image/upload/v2/protokeylabs/seo/new-fav.png');

        // Sync static index.html cleanly
        $tmpHtml = storage_path('app/test-seo-index.html');
        File::put($tmpHtml, '<!DOCTYPE html><html><head><title>Old</title><link rel="icon" type="image/svg+xml" href="/favicon.svg" /></head><body><div id="app"></div></body></html>');
        try {
            $ok = app(SeoSettingsService::class)->syncIndexHtml($tmpHtml);
            $this->assertTrue($ok);
            $synced = File::get($tmpHtml);
            $this->assertStringContainsString('<title>Custom SEO Title — ProtoKeyLabs</title>', $synced);
            $this->assertStringContainsString('content="https://res.cloudinary.com/demo/image/upload/v2/protokeylabs/seo/new-og.png"', $synced);
            $this->assertStringContainsString('href="https://res.cloudinary.com/demo/image/upload/v2/protokeylabs/seo/new-fav.png"', $synced);
            $this->assertStringContainsString('name="twitter:site" content="@protokeylabs"', $synced);
            $this->assertStringContainsString('name="google-site-verification" content="abc123_VERIFY-tag"', $synced);
        } finally {
            File::delete($tmpHtml);
        }
    }
}
