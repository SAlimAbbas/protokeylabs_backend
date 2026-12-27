<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\CurrencyRate;
use App\Models\Order;
use App\Models\Product;
use App\Models\Series;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\CaptchaService;
use App\Services\OrderService;
use App\Services\ProductFilterService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\TestCase;

class LaunchSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        SymfonyRequest::setTrustedHosts([]);
        parent::tearDown();
    }

    public function test_section1_1_foreign_host_header_rejected_and_production_urls_use_app_url(): void
    {
        // Foreign forged Host header returns HTTP 400
        $this->postJson('http://evil.example/api/auth/register', [
            'name' => 'Victim',
            'email' => 'victim@example.com',
            'password' => 'CollectorPass#2026!',
            'password_confirmation' => 'CollectorPass#2026!',
        ])->assertStatus(400);

        // Forced APP_URL root in production locks verification signed routes to configured host
        $originalRoot = url('/');
        try {
            config()->set('app.url', 'https://api.protokeylab.com');
            AppServiceProvider::enforceConfiguredAppUrl(true, 'https://api.protokeylab.com');

            $signedUrl = URL::temporarySignedRoute(
                'verification.verify',
                now()->addMinutes(60),
                ['id' => 42, 'hash' => sha1('victim@example.com')]
            );

            $parsed = parse_url($signedUrl);
            $this->assertSame('https', $parsed['scheme'] ?? null);
            $this->assertSame('api.protokeylab.com', $parsed['host'] ?? null);
        } finally {
            URL::forceRootUrl($originalRoot);
            URL::forceScheme(null);
        }
    }

    public function test_section1_1_trusted_hosts_and_ci_read_config_for_cached_config(): void
    {
        $originalUrl = config('app.url');
        $originalTrusted = config('app.trusted_hosts');
        $prevEnv = getenv('TRUSTED_HOSTS');

        try {
            // Simulate cached config: raw env() returns null while config() holds cached values
            putenv('TRUSTED_HOSTS');
            unset($_ENV['TRUSTED_HOSTS'], $_SERVER['TRUSTED_HOSTS']);

            config()->set('app.url', 'https://api.example.test');
            config()->set('app.trusted_hosts', 'api.example.test,health.internal.test');
            SymfonyRequest::setTrustedHosts([]);

            $this->getJson('http://api.example.test/api/categories')->assertOk();
            $this->getJson('http://health.internal.test/api/categories')->assertOk();
            $this->getJson('http://evil.example.test/api/categories')->assertStatus(400);

            // Ensure runtime files read config() instead of raw env() so config:cache never drops them
            $this->assertStringNotContainsString('env(', file_get_contents(app_path('Http/Middleware/EnforceTrustedHosts.php')) ?: '');
            $this->assertStringNotContainsString('env(', file_get_contents(base_path('bootstrap/app.php')) ?: '');
            $this->assertStringNotContainsString('env(', file_get_contents(app_path('Providers/AppServiceProvider.php')) ?: '');

            $envExample = file_get_contents(base_path('.env.example')) ?: '';
            $this->assertStringContainsString('TRUSTED_HOSTS=', $envExample);
        } finally {
            if ($prevEnv !== false) {
                putenv("TRUSTED_HOSTS={$prevEnv}");
                $_ENV['TRUSTED_HOSTS'] = $prevEnv;
                $_SERVER['TRUSTED_HOSTS'] = $prevEnv;
            }
            config()->set('app.url', $originalUrl);
            config()->set('app.trusted_hosts', $originalTrusted);
            SymfonyRequest::setTrustedHosts([]);
        }
    }

    public function test_section1_2_product_filter_caps_inputs_and_bounds_queries_with_500_groups(): void
    {
        $category = Category::create(['name' => 'Statues', 'slug' => 'statues', 'is_active' => true]);
        $series = Series::create(['name' => 'Line A', 'slug' => 'line-a', 'is_active' => true]);
        $brand = Brand::create(['name' => 'Studio X', 'slug' => 'studio-x', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'series_id' => $series->id,
            'brand_id' => $brand->id,
            'name' => 'Alpha Figure',
            'slug' => 'alpha-figure',
            'sku' => 'ALPHA-1',
            'short_description' => 'Hand-painted collectible resin statue.',
            'description' => '<p>Detailed collectible resin figure.</p>',
            'price' => 99.99,
            'stock_qty' => 5,
            'is_active' => true,
        ]);

        $attr = Attribute::create(['name' => 'Scale', 'slug' => 'scale', 'type' => 'checkbox', 'sort_order' => 1]);
        $val = AttributeValue::create(['attribute_id' => $attr->id, 'value' => '1/6', 'slug' => '1-6', 'sort_order' => 1]);
        DB::table('product_attribute_values')->insert([
            'product_id' => $product->id,
            'attribute_value_id' => $val->id,
        ]);

        $manyAttributes = [];
        for ($i = 0; $i < 500; $i++) {
            $values = [];
            for ($j = 0; $j < 30; $j++) {
                $values[] = "val-{$j}";
            }
            $manyAttributes["attr_{$i}"] = $values;
        }
        $manyAttributes[str_repeat('a', 81)] = ['should-drop'];

        $manyBrands = [];
        $manySeries = [];
        for ($i = 0; $i < 40; $i++) {
            $manyBrands[] = "brand-{$i}";
            $manySeries[] = "series-{$i}";
        }
        $manyBrands[] = str_repeat('b', 81);
        $manySeries[] = str_repeat('s', 81);

        // Verify normalized caps directly
        $req = Request::create('/api/products', 'GET', [
            'attributes' => $manyAttributes,
            'brands' => $manyBrands,
            'series' => $manySeries,
            'category' => str_repeat('c', 81),
        ]);

        /** @var ProductFilterService $filterService */
        $filterService = app(ProductFilterService::class);
        $normalized = $filterService->normalizeFilters($req);

        $this->assertNull($normalized['category']);
        $this->assertCount(20, $normalized['brands']);
        $this->assertCount(20, $normalized['series']);
        $this->assertCount(8, $normalized['attributes']);
        foreach ($normalized['attributes'] as $attrSlug => $vals) {
            $this->assertLessThanOrEqual(80, mb_strlen((string) $attrSlug));
            $this->assertCount(20, $vals);
            foreach ($vals as $v) {
                $this->assertLessThanOrEqual(80, mb_strlen((string) $v));
            }
        }

        // Send 500 groups over HTTP and verify response is 200 with bounded query count
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/products?' . http_build_query([
            'attributes' => $manyAttributes,
            'brands' => $manyBrands,
            'series' => $manySeries,
        ]))->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(35, $queryCount);
    }

    public function test_section1_3_testing_env_guard_refuses_non_ci_web_boot_and_payment_has_no_test_fallback(): void
    {
        // Refuses APP_ENV=testing outside CI / CLI PHPUnit
        $threw = false;
        try {
            AppServiceProvider::enforceTestingEnvironmentGuard('testing', false, 'fpm-fcgi', false);
        } catch (\RuntimeException $e) {
            $threw = true;
        }
        $this->assertTrue($threw);

        // Allows testing in CI
        AppServiceProvider::enforceTestingEnvironmentGuard('testing', true, 'fpm-fcgi', false);

        // Ensure OrderService contains no test-only branches
        $orderServiceSource = file_get_contents(app_path('Services/OrderService.php')) ?: '';
        $this->assertStringNotContainsString('runningUnitTests', $orderServiceSource);

        // Without an INR CurrencyRate row, prepareRazorpayCharge fails closed rather than falling back to 1.0
        config()->set('services.razorpay.currency', 'INR');
        config()->set('services.exchangerate.key', '');
        CurrencyRate::where('code', 'INR')->delete();

        $order = Order::create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'razorpay',
            'subtotal' => 89.99,
            'total' => 89.99,
            'guest_email' => 'nofx@example.com',
            'shipping_name' => 'Buyer',
            'shipping_phone' => '9999999999',
            'shipping_address_line1' => '1 Road',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);

        $this->expectException(\RuntimeException::class);
        app(OrderService::class)->prepareRazorpayCharge($order);
    }

    public function test_section1_4_captcha_audio_removed_and_turnstile_fails_closed_in_production(): void
    {
        config()->set('services.captcha.required', false);
        $challenge = $this->getJson('/api/captcha/challenge')->assertOk();
        $captchaId = (string) $challenge->json('captcha_id');

        $this->getJson("/api/captcha/audio/{$captchaId}")->assertStatus(404);
        $this->assertFalse(method_exists(CaptchaService::class, 'renderAudioWav'));

        // Simulate production with missing Turnstile secret -> Turnstile middleware fails closed (503)
        $originalEnv = $this->app['env'];
        $originalUrl = config('app.url');
        $this->app->detectEnvironment(fn () => 'production');
        try {
            config()->set('app.url', 'https://api.protokeylab.com');
            config()->set('services.turnstile.secret', '');
            $this->postJson('https://api.protokeylab.com/api/contact', [
                'name' => 'Bot Check',
                'email' => 'check@example.com',
                'subject' => 'Turnstile test',
                'message' => 'Checking Turnstile fail-closed behavior in production.',
            ])->assertStatus(503);
        } finally {
            config()->set('app.url', $originalUrl);
            SymfonyRequest::setTrustedHosts([]);
            $this->app->detectEnvironment(fn () => $originalEnv);
        }
    }

    public function test_section1_4_turnstile_hostname_and_idempotency_verified(): void
    {
        // Verify siteverify hostname matching and idempotency_key when TURNSTILE_HOSTNAMES is configured
        config()->set('services.turnstile.secret', 'turnstile-secret-test');
        config()->set('services.turnstile.hostnames', 'protokeylab.com,www.protokeylab.com');
        config()->set('services.captcha.required', false);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
                ->push(['success' => true, 'hostname' => 'evil-site.example'], 200)
                ->push(['success' => true, 'hostname' => 'protokeylab.com'], 200),
        ]);

        $this->postJson('/api/contact', [
            'name' => 'Wrong Host',
            'email' => 'wrong@example.com',
            'subject' => 'Hostname check',
            'message' => 'Should reject mismatched Turnstile hostname cleanly.',
            'turnstile_token' => 'tok-wrong-host',
        ])->assertStatus(422);

        $this->postJson('/api/contact', [
            'name' => 'Valid Host',
            'email' => 'valid@example.com',
            'subject' => 'Hostname check',
            'message' => 'Should accept allowlisted Turnstile hostname cleanly.',
            'turnstile_token' => 'tok-valid-host',
        ])->assertOk();

        Http::assertSent(fn ($req) => $req->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && !empty($req['idempotency_key'])
            && $req['secret'] === 'turnstile-secret-test');
    }

    public function test_section2_admin_mfa_requirement_csp_headers_and_google_oauth_production_redirect(): void
    {
        // 1. Admin MFA requirement blocks operational endpoints until MFA is enrolled
        config()->set('services.admin.require_mfa', true);
        $admin = AdminUser::create([
            'name' => 'Ops Admin',
            'email' => 'mfa-required@protokeylab.com',
            'password' => Hash::make('StrongAdminPass#2026!'),
            'role' => 'super_admin',
            'is_super_admin' => true,
            'mfa_enabled' => false,
        ]);

        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        // Blocked from operational endpoints until MFA enabled
        $this->getJson('/api/admin/orders')
            ->assertStatus(403)
            ->assertJsonPath('mfa_setup_required', true);

        // Still allowed to run MFA setup and enable
        $setup = $this->postJson('/api/admin/auth/mfa/setup', [
            'current_password' => 'StrongAdminPass#2026!',
        ])->assertOk();

        $secret = (string) $setup->json('secret');
        $code = app(TotpService::class)->generateCode($secret);

        $this->postJson('/api/admin/auth/mfa/enable', [
            'current_password' => 'StrongAdminPass#2026!',
            'code' => $code,
        ])->assertOk();

        Sanctum::actingAs($admin->fresh(), ['admin'], 'sanctum');
        $this->getJson('/api/admin/orders')->assertOk();

        // 2. API and Frontend Host CSP headers verified
        $apiRes = $this->getJson('/api/categories')->assertOk();
        $apiRes->assertHeader('X-Frame-Options', 'DENY');
        $apiRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $apiRes->headers->get('Content-Security-Policy'));

        $frontendHeadersPath = base_path('../frontend/public/_headers');
        $frontendVercelPath = base_path('../frontend/vercel.json');
        $this->assertFileExists($frontendHeadersPath);
        $this->assertFileExists($frontendVercelPath);
        $headersTxt = file_get_contents($frontendHeadersPath) ?: '';
        $vercelTxt = file_get_contents($frontendVercelPath) ?: '';
        foreach ([$headersTxt, $vercelTxt] as $cspSource) {
            $this->assertStringContainsString("frame-ancestors 'none'", $cspSource);
            $this->assertStringContainsString("object-src 'none'", $cspSource);
            $this->assertMatchesRegularExpression('/img-src[^;]*https:\/\/api\.example\.com/', $cspSource);
            $this->assertMatchesRegularExpression('/media-src[^;]*https:\/\/api\.example\.com/', $cspSource);
            $this->assertMatchesRegularExpression('/connect-src[^;]*https:\/\/api\.example\.com/', $cspSource);
            $this->assertDoesNotMatchRegularExpression('/connect-src\s+[^;]*\bhttps:(?!\/\/)/', $cspSource);
        }
        $this->assertStringContainsString('Content-Security-Policy:', $headersTxt);
        $this->assertStringContainsString('Content-Security-Policy', $vercelTxt);

        // 3. Relative GOOGLE_REDIRECT_URI in production ignores forged headers / uses APP_URL
        $originalEnv = $this->app['env'];
        $originalUrl = config('app.url');
        $this->app->detectEnvironment(fn () => 'production');
        try {
            config()->set('app.url', 'https://api.protokeylab.com');
            config()->set('services.google.client_id', 'google-client-id');
            config()->set('services.google.client_secret', 'google-client-secret');
            config()->set('services.google.redirect', '/api/auth/google/callback');

            $googleRes = $this->getJson('https://api.protokeylab.com/api/auth/google/url?redirect=/account/orders')
                ->assertOk()
                ->assertJsonPath('configured', true);

            $this->assertStringContainsString(
                urlencode('https://api.protokeylab.com/api/auth/google/callback'),
                (string) $googleRes->json('url')
            );
        } finally {
            config()->set('app.url', $originalUrl);
            SymfonyRequest::setTrustedHosts([]);
            $this->app->detectEnvironment(fn () => $originalEnv);
        }
    }
}
