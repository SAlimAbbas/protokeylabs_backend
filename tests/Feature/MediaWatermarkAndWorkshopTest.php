<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Banner;
use App\Models\HomeSection;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\CloudinaryService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MediaWatermarkAndWorkshopTest extends TestCase
{
    use RefreshDatabase;

    protected function makeAdmin(): AdminUser
    {
        return AdminUser::create([
            'name' => 'Media Admin',
            'email' => 'media-admin-' . uniqid() . '@protokeylabs.test',
            'password' => Hash::make('AdminPass#2026!'),
            'is_super_admin' => true,
        ]);
    }

    public function test_watermark_url_applies_to_existing_images_and_videos_idempotently(): void
    {
        /** @var SettingService $settings */
        $settings = app(SettingService::class);
        $cloudinary = new CloudinaryService($settings);

        $rawImg = 'https://res.cloudinary.com/demo/image/upload/v1765/protokeylabs/products/statue.jpg';
        $rawVideo = 'https://res.cloudinary.com/demo/video/upload/v1765/protokeylabs/videos/reel.mp4';
        $logoUrl = 'https://res.cloudinary.com/demo/image/upload/v1765/protokeylabs/watermark/pkl-logo.png';

        $this->assertNull($cloudinary->buildWatermarkUrlSegment());
        $this->assertSame($rawImg, $cloudinary->applyWatermarkToUrl($rawImg));
        $this->assertSame($rawVideo, $cloudinary->applyWatermarkToUrl($rawVideo));

        $settings->set('watermark_enabled', '1', 'media', false);
        $this->assertNull($cloudinary->buildWatermarkUrlSegment());

        $settings->set('watermark_logo_public_id', 'protokeylabs/watermark/pkl-logo', 'media', false);
        $settings->set('watermark_opacity', 65, 'media', false);
        $settings->set('watermark_position', 'south_east', 'media', false);
        $settings->set('watermark_scale_pct', 20, 'media', false);

        $segment = $cloudinary->buildWatermarkUrlSegment();
        $this->assertSame('l_protokeylabs:watermark:pkl-logo/c_scale,w_0.20,fl_relative/o_65/fl_layer_apply,fl_no_overflow,g_south_east,x_20,y_20', $segment);

        $stampedImg = $cloudinary->applyWatermarkToUrl($rawImg);
        $stampedVid = $cloudinary->applyWatermarkToUrl($rawVideo);

        $this->assertSame(
            "https://res.cloudinary.com/demo/image/upload/{$segment}/v1765/protokeylabs/products/statue.jpg",
            $stampedImg
        );
        $this->assertSame(
            "https://res.cloudinary.com/demo/video/upload/{$segment}/v1765/protokeylabs/videos/reel.mp4",
            $stampedVid
        );

        // Idempotent: never stacks a second watermark segment, never watermarks logo asset itself
        $this->assertSame($stampedImg, $cloudinary->applyWatermarkToUrl($stampedImg));
        $this->assertSame($logoUrl, $cloudinary->applyWatermarkToUrl($logoUrl));
        $this->assertSame('https://example.com/local.jpg', $cloudinary->applyWatermarkToUrl('https://example.com/local.jpg'));

        // Tiled placement repeats watermark across the full image and video
        $settings->set('watermark_position', 'tiled', 'media', false);
        $tiledSegment = $cloudinary->buildWatermarkUrlSegment();
        $this->assertSame('l_protokeylabs:watermark:pkl-logo/c_scale,w_0.20,fl_relative/o_65/fl_layer_apply,fl_tiled', $tiledSegment);
        $this->assertSame(
            "https://res.cloudinary.com/demo/image/upload/{$tiledSegment}/v1765/protokeylabs/banners/hero.png",
            $cloudinary->applyWatermarkToUrl('https://res.cloudinary.com/demo/image/upload/v1765/protokeylabs/banners/hero.png')
        );

        // Center placement omits x/y offsets and invalid position falls back safely to south_east
        $settings->set('watermark_position', 'center', 'media', false);
        $this->assertStringEndsWith('fl_layer_apply,fl_no_overflow,g_center', (string) $cloudinary->buildWatermarkUrlSegment());

        $settings->set('watermark_position', 'invalid_pos', 'media', false);
        $this->assertStringContainsString('g_south_east', (string) $cloudinary->buildWatermarkUrlSegment());
    }

    public function test_storefront_responses_apply_watermark_to_existing_catalog_media_while_admin_stays_raw(): void
    {
        $admin = $this->makeAdmin();
        /** @var SettingService $settings */
        $settings = app(SettingService::class);
        $settings->set('watermark_enabled', '1', 'media', false);
        $settings->set('watermark_logo_public_id', 'protokeylabs/watermark/pkl-logo', 'media', false);
        $settings->set('watermark_opacity', 75, 'media', false);
        $settings->set('watermark_position', 'south_east', 'media', false);
        $settings->set('watermark_scale_pct', 18, 'media', false);
        $settings->set('home_short_video_enabled', '1', 'media', false);
        $settings->set('home_short_video_url', 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/videos/reel.mp4', 'media', false);
        $settings->set('home_short_video_poster', 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/videos/reel.jpg', 'media', false);

        $product = Product::create([
            'name' => 'Watermarked Diorama',
            'slug' => 'watermarked-diorama',
            'short_description' => 'Studio collectible',
            'description' => '<p>Test</p>',
            'price' => 120,
            'stock_qty' => 3,
            'is_active' => true,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'url' => 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/products/pic1.jpg',
            'media_type' => 'image',
            'is_primary' => true,
            'sort_order' => 1,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'url' => 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/products/spin.mp4',
            'thumbnail_url' => 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/products/spin.jpg',
            'media_type' => 'video',
            'is_primary' => false,
            'sort_order' => 2,
        ]);

        $detail = $this->getJson('/api/products/watermarked-diorama')->assertOk();
        $this->assertStringContainsString('l_protokeylabs:watermark:pkl-logo', (string) $detail->json('product.primary_image_url'));
        $this->assertStringContainsString('l_protokeylabs:watermark:pkl-logo', (string) $detail->json('product.images.1.url'));
        $this->assertStringContainsString('l_protokeylabs:watermark:pkl-logo', (string) $detail->json('product.images.1.thumbnail_url'));

        $home = $this->getJson('/api/home')->assertOk();
        $this->assertStringContainsString('l_protokeylabs:watermark:pkl-logo', (string) $home->json('settings.short_video.url'));
        $this->assertStringContainsString('l_protokeylabs:watermark:pkl-logo', (string) $home->json('settings.short_video.poster'));

        // Admin product list preserves raw DB URLs so editing doesn't duplicate transforms
        Sanctum::actingAs($admin, ['admin'], 'sanctum');
        $adminList = $this->getJson('/api/admin/products')->assertOk();
        $adminPicUrl = (string) ($adminList->json('products.data.0.primary_image_url') ?? $adminList->json('products.0.primary_image_url') ?? '');
        $this->assertStringNotContainsString('fl_layer_apply', $adminPicUrl);
    }

    public function test_admin_can_upload_watermark_logo_and_update_watermark_settings(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $mock = $this->createMock(CloudinaryService::class);
        $mock->expects($this->once())
            ->method('uploadWatermarkLogo')
            ->willReturn([
                'success' => true,
                'url' => 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/watermark/logo.png',
                'thumbnail_url' => 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/watermark/logo.png',
                'public_id' => 'protokeylabs/watermark/logo',
                'media_type' => 'image',
                'watermarked' => false,
            ]);
        $this->app->instance(CloudinaryService::class, $mock);

        $logoFile = UploadedFile::fake()->image('brand-logo.png', 400, 140);
        $this->post('/api/admin/media/watermark-logo', [
            'file' => $logoFile,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('public_id', 'protokeylabs/watermark/logo')
            ->assertJsonPath('watermark_enabled', true);

        $this->postJson('/api/admin/settings', [
            'watermark_opacity' => 80,
            'watermark_position' => 'north_west',
            'watermark_scale_pct' => 22,
        ])->assertOk();

        $this->getJson('/api/admin/settings')
            ->assertOk()
            ->assertJsonPath('settings.watermark_enabled', true)
            ->assertJsonPath('settings.watermark_logo_public_id', 'protokeylabs/watermark/logo')
            ->assertJsonPath('settings.watermark_opacity', 80)
            ->assertJsonPath('settings.watermark_position', 'north_west')
            ->assertJsonPath('settings.watermark_scale_pct', 22);
    }

    public function test_admin_can_upload_short_video_reel_and_home_exposes_config(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $this->partialMock(CloudinaryService::class, function ($mock) {
            $mock->shouldReceive('uploadMedia')
                ->once()
                ->withArgs(fn ($file, string $folder, array $opts) => $folder === 'protokeylabs/videos'
                    && ($opts['video_only'] ?? false) === true
                    && ($opts['max_duration'] ?? null) === 60.0)
                ->andReturn([
                    'success' => true,
                    'url' => 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/videos/reel.mp4',
                    'thumbnail_url' => 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/videos/reel.jpg',
                    'public_id' => 'protokeylabs/videos/reel',
                    'media_type' => 'video',
                    'width' => 1080,
                    'height' => 1920,
                    'duration' => 38.4,
                ]);
        });

        $videoFile = UploadedFile::fake()->create('studio-reel.mp4', 2048, 'video/mp4');
        $this->post('/api/admin/media/short-video', [
            'file' => $videoFile,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('home_short_video_enabled', true)
            ->assertJsonPath('duration', 38.4);

        $this->postJson('/api/admin/settings', [
            'home_short_video_title' => 'Sculpting in 8K Resin',
            'home_short_video_cta_label' => 'Browse shop',
            'home_short_video_cta_href' => '/shop',
            'home_short_video_delay_ms' => 6000,
        ])->assertOk();

        $this->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('settings.short_video.enabled', true)
            ->assertJsonPath('settings.short_video.url', 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/videos/reel.mp4')
            ->assertJsonPath('settings.short_video.poster', 'https://res.cloudinary.com/demo/video/upload/v1/protokeylabs/videos/reel.jpg')
            ->assertJsonPath('settings.short_video.title', 'Sculpting in 8K Resin')
            ->assertJsonPath('settings.short_video.cta_label', 'Browse shop')
            ->assertJsonPath('settings.short_video.cta_href', '/shop')
            ->assertJsonPath('settings.short_video.delay_ms', 6000);

        // Unsafe javascript: scheme is blocked on short video CTA href
        $this->postJson('/api/admin/settings', [
            'home_short_video_cta_href' => 'javascript:alert(1)',
        ])->assertUnprocessable();
    }

    public function test_short_video_rejects_over_60_seconds_validation_error(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $mock = $this->createMock(CloudinaryService::class);
        $mock->expects($this->once())
            ->method('uploadMedia')
            ->willThrowException(new \InvalidArgumentException('Video duration (75s) exceeds the 60s maximum.'));
        $this->app->instance(CloudinaryService::class, $mock);

        $videoFile = UploadedFile::fake()->create('too-long.mp4', 2048, 'video/mp4');
        $this->post('/api/admin/media/short-video', [
            'file' => $videoFile,
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);
    }

    public function test_workshop_gallery_section_validation_and_home_payload(): void
    {
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        // Rejects empty images or unsafe URLs
        $this->postJson('/api/admin/home-sections', [
            'type' => 'workshop_gallery',
            'title' => 'Workshop',
            'config' => ['images' => []],
        ])->assertUnprocessable();

        $this->postJson('/api/admin/home-sections', [
            'type' => 'workshop_gallery',
            'title' => 'Workshop',
            'config' => [
                'images' => [
                    ['url' => 'javascript:alert(1)', 'caption' => 'Bad'],
                ],
            ],
        ])->assertUnprocessable();

        // Valid workshop gallery creates section and resolves in GET /api/home
        $createRes = $this->postJson('/api/admin/home-sections', [
            'type' => 'workshop_gallery',
            'title' => 'Inside our workshop',
            'subtitle' => 'From raw SLA resin supports to hand-painted exhibition bases.',
            'is_active' => true,
            'config' => [
                'images' => [
                    [
                        'url' => 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/workshop/cure-station.jpg',
                        'caption' => 'UV curing & ultrasonic wash bay',
                        'aspect' => 'portrait',
                    ],
                    [
                        'url' => 'https://res.cloudinary.com/demo/image/upload/v1/protokeylabs/workshop/airbrush.jpg',
                        'caption' => 'Multi-layer lacquer booth',
                        'aspect' => 'landscape',
                    ],
                ],
            ],
        ])->assertCreated();

        $sectionId = $createRes->json('section.id');
        $this->assertDatabaseHas('home_sections', ['id' => $sectionId, 'type' => 'workshop_gallery']);

        $homeRes = $this->getJson('/api/home')->assertOk();
        $workshopSections = array_values(array_filter(
            $homeRes->json('sections') ?? [],
            fn (array $s) => ($s['type'] ?? '') === 'workshop_gallery'
        ));

        $this->assertCount(1, $workshopSections);
        $this->assertSame('Inside our workshop', $workshopSections[0]['title']);
        $this->assertCount(2, $workshopSections[0]['images']);
        $this->assertSame('UV curing & ultrasonic wash bay', $workshopSections[0]['images'][0]['caption']);
        $this->assertSame('portrait', $workshopSections[0]['images'][0]['aspect']);
    }
}
