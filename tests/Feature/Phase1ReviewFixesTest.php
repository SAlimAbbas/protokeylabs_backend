<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Series;
use App\Models\Setting;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Models\User;
use App\Services\GoogleAuthService;
use App\Services\RazorpayPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase1ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $zone = ShippingZone::create([
            'name' => 'Domestic Test Zone',
            'standard_rate_usd' => 9.99,
            'express_rate_usd' => 24.99,
            'free_shipping_threshold_usd' => 75.0,
            'estimated_days_min' => 3,
            'estimated_days_max' => 7,
            'cod_allowed' => true,
            'is_active' => true,
        ]);
        ShippingZoneCountry::create([
            'zone_id' => $zone->id,
            'country_iso2' => 'IN',
            'country_name' => 'India',
        ]);
    }

    protected function makeAdmin(string $email = 'admin@protokeylab.com'): AdminUser
    {
        return AdminUser::create([
            'name' => 'Test Admin',
            'email' => $email,
            'password' => Hash::make('VeryStrongAdminPass#2026!'),
            'is_super_admin' => true,
        ]);
    }

    protected function makeUser(string $email = 'collector@example.com', bool $verified = true): User
    {
        return User::create([
            'name' => 'Collector One',
            'email' => $email,
            'password' => Hash::make('CollectorPass#2026!'),
            'is_active' => true,
            'email_verified_at' => $verified ? now() : null,
        ]);
    }

    protected function makeVariantProduct(float $basePrice = 50.0, float $varPrice = 180.0, int $stock = 5): array
    {
        $product = Product::create([
            'name' => 'Variant Statue',
            'slug' => 'variant-statue-' . uniqid(),
            'short_description' => 'Hand sculpted resin',
            'description' => 'Detailed hand painted statue',
            'price' => $basePrice,
            'sku' => 'PKL-VAR-' . uniqid(),
            'stock_qty' => $stock,
            'is_active' => true,
        ]);

        $variation = ProductVariation::create([
            'product_id' => $product->id,
            'scale' => '1/4',
            'scale_label' => '1/4 Grand Scale',
            'height_cm' => 45.0,
            'price' => $varPrice,
            'sku' => 'PKL-VAR-14-' . uniqid(),
            'stock_qty' => $stock,
            'is_default' => true,
        ]);

        return [$product, $variation];
    }

    protected function makeSimpleProduct(float $price = 85.0, int $stock = 5): Product
    {
        return Product::create([
            'name' => 'Simple Statue',
            'slug' => 'simple-statue-' . uniqid(),
            'short_description' => 'Simple resin piece',
            'description' => 'Single edition sculpt',
            'price' => $price,
            'sku' => 'PKL-SMP-' . uniqid(),
            'stock_qty' => $stock,
            'is_active' => true,
        ]);
    }

    public function test_a1_payment_replay_and_refunded_status_cannot_revive_refunded_or_cancelled_order(): void
    {
        config(['services.razorpay.webhook_secret' => 'whsec_test_123']);

        $user = $this->makeUser();
        $order = Order::create([
            'user_id' => $user->id,
            'status' => 'cancelled',
            'payment_status' => 'refunded',
            'payment_method' => 'razorpay',
            'razorpay_order_id' => 'order_rzp_refunded_1',
            'razorpay_payment_id' => 'pay_rzp_refunded_1',
            'refund_id' => 'rfnd_123',
            'subtotal' => 100.00,
            'total' => 100.00,
            'shipping_name' => 'Collector',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'cancelled_at' => now(),
            'refunded_at' => now(),
        ]);

        // 1st call: status=refunded (even with captured=true) -> 422
        // 2nd call: status=captured on refunded order -> 409 (cannot revive)
        $mock = $this->createMock(RazorpayPaymentService::class);
        $mock->method('verifyPaymentSignature')->willReturn(true);
        $mock->method('verifyWebhookSignature')->willReturnCallback(
            fn (string $raw, ?string $sig): bool => $sig !== null && hash_equals(hash_hmac('sha256', $raw, 'whsec_test_123'), $sig)
        );
        $mock->method('getCurrency')->willReturn('INR');
        $mock->method('fetchPayment')->willReturnOnConsecutiveCalls(
            [
                'id' => 'pay_rzp_refunded_1',
                'order_id' => 'order_rzp_refunded_1',
                'amount' => 10000,
                'currency' => 'INR',
                'status' => 'refunded',
                'captured' => true,
            ],
            [
                'id' => 'pay_rzp_refunded_1',
                'order_id' => 'order_rzp_refunded_1',
                'amount' => 10000,
                'currency' => 'INR',
                'status' => 'captured',
                'captured' => true,
            ]
        );
        $this->app->instance(RazorpayPaymentService::class, $mock);
        \App\Models\CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 1.0, 'fetched_at' => now()]);

        $this->postJson('/api/payment/verify', [
            'order_number' => $order->order_number,
            'razorpay_order_id' => 'order_rzp_refunded_1',
            'razorpay_payment_id' => 'pay_rzp_refunded_1',
            'razorpay_signature' => 'valid_sig',
        ])->assertStatus(422);

        $this->postJson('/api/payment/verify', [
            'order_number' => $order->order_number,
            'razorpay_order_id' => 'order_rzp_refunded_1',
            'razorpay_payment_id' => 'pay_rzp_refunded_1',
            'razorpay_signature' => 'valid_sig',
        ])->assertStatus(409);

        $fresh = $order->fresh();
        $this->assertEquals('cancelled', $fresh->status);
        $this->assertEquals('refunded', $fresh->payment_status);

        // Webhook replay against refunded order must also be rejected without reviving
        $payload = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_rzp_webhook_1',
                        'order_id' => 'order_rzp_refunded_1',
                        'amount' => 10000,
                        'currency' => 'INR',
                        'status' => 'captured',
                    ],
                ],
            ],
        ]);
        $sig = hash_hmac('sha256', $payload, 'whsec_test_123');

        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig,
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_replay_refunded_1',
        ], $payload)->assertStatus(409);

        $this->assertEquals('cancelled', $order->fresh()->status);
        $this->assertEquals('refunded', $order->fresh()->payment_status);
    }

    public function test_a2_late_payment_after_expiry_never_confirms_without_stock_and_refunds_or_flags_needs_refund(): void
    {
        config(['services.razorpay.webhook_secret' => 'whsec_test_a2']);

        $mock = $this->createMock(RazorpayPaymentService::class);
        $mock->method('isOnlineEnabled')->willReturn(true);
        $mock->method('getKeyId')->willReturn('rzp_test_key');
        $mock->method('getCurrency')->willReturn('INR');
        $mock->method('verifyWebhookSignature')->willReturnCallback(
            fn (string $raw, ?string $sig): bool => $sig !== null && hash_equals(hash_hmac('sha256', $raw, 'whsec_test_a2'), $sig)
        );
        $mock->method('createRazorpayOrder')->willReturnOnConsecutiveCalls('order_rzp_late_1', 'order_rzp_late_2');
        $mock->expects($this->exactly(2))
            ->method('refundPayment')
            ->willReturnOnConsecutiveCalls('rfnd_auto_late_1', null);
        $this->app->instance(RazorpayPaymentService::class, $mock);
        \App\Models\CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 1.0, 'fetched_at' => now()]);

        [$product, $variation] = $this->makeVariantProduct(50.0, 100.0, 5);
        $user = $this->makeUser('latebuyer@example.com');
        Sanctum::actingAs($user);

        // Order 1: auto-refund succeeds after expiration
        $res1 = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 2]],
            'shipping_name' => 'Late Buyer',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'razorpay',
        ])->assertStatus(200);

        $order1 = Order::where('order_number', $res1->json('order_number'))->firstOrFail();
        $this->assertEquals(3, $variation->fresh()->stock_qty);

        // Expire order 1 -> stock returns to 5
        DB::table('orders')->where('id', $order1->id)->update(['expires_at' => now()->subMinutes(5)]);
        Artisan::call('orders:expire-unpaid');
        $this->assertEquals('cancelled', $order1->fresh()->status);
        $this->assertEquals(5, $variation->fresh()->stock_qty);

        // Late payment webhook arrives -> must stay cancelled, stock stays 5, refunded automatically
        $payload1 = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_late_1',
                        'order_id' => 'order_rzp_late_1',
                        'amount' => (int) round(((float) $order1->total) * 100),
                        'currency' => 'INR',
                        'status' => 'captured',
                    ],
                ],
            ],
        ]);
        $sig1 = hash_hmac('sha256', $payload1, 'whsec_test_a2');

        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig1,
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_late_1',
        ], $payload1)->assertStatus(200);

        $fresh1 = $order1->fresh();
        $this->assertEquals('cancelled', $fresh1->status);
        $this->assertEquals('refunded', $fresh1->payment_status);
        $this->assertEquals('rfnd_auto_late_1', $fresh1->refund_id);
        $this->assertEquals('pay_late_1', $fresh1->razorpay_payment_id);
        $this->assertEquals(5, $variation->fresh()->stock_qty);

        // Order 2: auto-refund fails -> needs_refund=true flag saved
        $res2 = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Late Buyer 2',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'razorpay',
        ])->assertStatus(200);

        $order2 = Order::where('order_number', $res2->json('order_number'))->firstOrFail();
        DB::table('orders')->where('id', $order2->id)->update(['expires_at' => now()->subMinutes(5)]);
        Artisan::call('orders:expire-unpaid');

        $payload2 = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_late_2',
                        'order_id' => 'order_rzp_late_2',
                        'amount' => (int) round(((float) $order2->total) * 100),
                        'currency' => 'INR',
                        'status' => 'captured',
                    ],
                ],
            ],
        ]);
        $sig2 = hash_hmac('sha256', $payload2, 'whsec_test_a2');

        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig2,
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_late_2',
        ], $payload2)->assertStatus(200);

        $fresh2 = $order2->fresh();
        $this->assertEquals('cancelled', $fresh2->status);
        $this->assertEquals('pending', $fresh2->payment_status);
        $this->assertEquals('pay_late_2', $fresh2->razorpay_payment_id);
        $this->assertTrue((bool) ($fresh2->payment_data['needs_refund'] ?? false));
    }

    public function test_a3_variant_product_requires_valid_variation_id_in_checkout_and_cart_and_removes_1_6_default(): void
    {
        [$variantProduct, $variation] = $this->makeVariantProduct(50.0, 180.0, 5);
        $simpleProduct = $this->makeSimpleProduct(85.0, 5);
        $user = $this->makeUser('variant@example.com');
        Sanctum::actingAs($user);

        // Variant product without variation_id (even with fake scale) rejected in cart/add, cart/sync, and checkout
        $this->postJson('/api/account/cart/add', [
            'product_id' => $variantProduct->id,
            'scale' => '1/4',
            'qty' => 1,
        ])->assertStatus(422);

        $this->postJson('/api/account/cart/sync', [
            'items' => [['product_id' => $variantProduct->id, 'scale' => '1/4', 'qty' => 1]],
        ])->assertStatus(422);

        $this->postJson('/api/checkout', [
            'items' => [['product_id' => $variantProduct->id, 'scale' => 'fake', 'qty' => 1]],
            'shipping_name' => 'Variant Buyer',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(422);

        // Valid variation_id computes strictly from variation row price ($180) and scale ('1/4')
        $res = $this->postJson('/api/checkout', [
            'items' => [
                ['product_id' => $variantProduct->id, 'variation_id' => $variation->id, 'qty' => 1],
                ['product_id' => $simpleProduct->id, 'qty' => 1],
            ],
            'shipping_name' => 'Variant Buyer',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(200);

        $order = Order::where('order_number', $res->json('order_number'))->with('items')->firstOrFail();
        $this->assertEquals(265.0, (float) $order->subtotal);

        $varItem = $order->items->firstWhere('product_id', $variantProduct->id);
        $smpItem = $order->items->firstWhere('product_id', $simpleProduct->id);
        $this->assertEquals(180.0, (float) $varItem->price);
        $this->assertEquals('1/4', $varItem->scale);
        $this->assertEquals(85.0, (float) $smpItem->price);
        $this->assertNull($smpItem->scale);
    }

    public function test_a4_admin_status_transitions_are_guarded_and_retry_refund_works(): void
    {
        $mock = $this->createMock(RazorpayPaymentService::class);
        $mock->method('refundPayment')->willReturnOnConsecutiveCalls(null, 'rfnd_retry_ok_1');
        $this->app->instance(RazorpayPaymentService::class, $mock);
        \App\Models\CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 1.0, 'fetched_at' => now()]);

        [$product, $variation] = $this->makeVariantProduct(50.0, 120.0, 5);
        $user = $this->makeUser('adminflow@example.com');
        $admin = $this->makeAdmin();

        Sanctum::actingAs($user);
        $res = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 2]],
            'shipping_name' => 'Flow Buyer',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(200);

        $order = Order::where('order_number', $res->json('order_number'))->firstOrFail();
        // Simulate it was paid via Razorpay and moved to processing
        $order->update([
            'payment_method' => 'razorpay',
            'payment_status' => 'paid',
            'razorpay_payment_id' => 'pay_retry_1',
            'status' => 'processing',
        ]);
        $this->assertEquals(3, $variation->fresh()->stock_qty);

        Sanctum::actingAs($admin);

        // Cannot manually set refunded
        $this->putJson("/api/admin/orders/{$order->id}/status", ['status' => 'refunded'])
            ->assertStatus(422);

        // Admin cancel from processing restores stock via OrderService::cancelOrder; first refund fails so needs_refund=true
        $this->putJson("/api/admin/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertStatus(200)
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.payment_data.needs_refund', true);

        $this->assertEquals(5, $variation->fresh()->stock_qty);

        // Cancelled is terminal: cannot revive to confirmed or cancel again
        $this->putJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])
            ->assertStatus(422);
        $this->putJson("/api/admin/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertStatus(422);
        $this->assertEquals(5, $variation->fresh()->stock_qty);

        // Retry refund succeeds via dedicated endpoint
        $this->postJson("/api/admin/orders/{$order->id}/refund-retry")
            ->assertStatus(200)
            ->assertJsonPath('order.payment_status', 'refunded')
            ->assertJsonPath('order.payment_data.needs_refund', false);
    }

    public function test_a5_google_oauth_binds_state_and_exchange_code_to_httponly_browser_nonce_cookie(): void
    {
        config([
            'services.google.client_id' => 'test-client-id.apps.googleusercontent.com',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'https://api.example.com/api/auth/google/callback',
            'services.frontend.url' => 'https://example.com',
        ]);

        $mock = $this->createMock(GoogleAuthService::class);
        $mock->method('isConfigured')->willReturn(true);
        $mock->method('getClientId')->willReturn('test-client-id.apps.googleusercontent.com');
        $mock->method('verifyIdToken')->willReturn([
            'sub' => 'google_sub_a5_1',
            'email' => 'oauth_a5@example.com',
            'name' => 'OAuth Nonce User',
            'picture' => null,
        ]);
        $this->app->instance(GoogleAuthService::class, $mock);

        // 1. Fetch OAuth URL -> must issue HttpOnly pkl_oauth_nonce cookie
        $urlRes = $this->getJson('/api/auth/google/url?redirect=/account/orders')->assertStatus(200);
        $nonceCookie = collect($urlRes->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'pkl_oauth_nonce');
        $this->assertNotNull($nonceCookie);
        $this->assertTrue($nonceCookie->isHttpOnly());

        parse_str(parse_url($urlRes->json('url'), PHP_URL_QUERY), $authQuery);
        $state = $authQuery['state'] ?? '';
        $this->assertNotEmpty($state);

        // Replaying state WITHOUT browser nonce cookie (login CSRF) fails and invalidates state
        $csrfAttempt = $this->get('/api/auth/google/callback?state=' . urlencode($state) . '&code=fake_code');
        $csrfAttempt->assertRedirect();
        $this->assertStringContainsString('error=invalid_state', (string) $csrfAttempt->headers->get('Location'));

        // 2. Now do clean browser flow WITH matching pkl_oauth_nonce cookie
        $urlRes2 = $this->getJson('/api/auth/google/url?redirect=/account/orders')->assertStatus(200);
        $nonceCookie2 = collect($urlRes2->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'pkl_oauth_nonce');
        parse_str(parse_url($urlRes2->json('url'), PHP_URL_QUERY), $authQuery2);
        $state2 = $authQuery2['state'];

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['id_token' => 'fake_id_token'], 200),
        ]);

        $callbackRes = $this->withUnencryptedCookie('pkl_oauth_nonce', $nonceCookie2->getValue())
            ->get('/api/auth/google/callback?state=' . urlencode($state2) . '&code=valid_auth_code');
        $callbackRes->assertRedirect();
        $location = (string) $callbackRes->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $cbQuery);
        $exchangeCode = $cbQuery['code'] ?? '';
        $this->assertNotEmpty($exchangeCode);

        // Attacker trying to exchange the leaked code WITHOUT the browser cookie fails (401)
        $this->unencryptedCookies = [];
        $this->withCredentials()
            ->postJson('/api/auth/google/exchange', ['code' => $exchangeCode])
            ->assertStatus(401);

        // Clean request WITH matching cookie succeeds once
        $user = $this->makeUser('oauth_a5_clean@example.com');
        $nonce3 = 'nonce_clean_exchange_32';
        Cache::put('oauth_exchange:clean_ex_code', [
            'user_id' => $user->id,
            'nonce_hash' => hash('sha256', $nonce3),
        ], now()->addSeconds(60));

        $this->withCredentials()
            ->withUnencryptedCookie('pkl_oauth_nonce', $nonce3)
            ->postJson('/api/auth/google/exchange', ['code' => 'clean_ex_code'])
            ->assertStatus(200)
            ->assertJsonPath('user.email', 'oauth_a5_clean@example.com');
    }

    public function test_a6_admin_login_enforces_per_ip_limit_across_emails_and_locks_out_after_5_failures(): void
    {
        $admin = $this->makeAdmin('real-admin@protokeylab.com');

        // 5 wrong attempts on same (email + IP) locks out that IP+email (429), without locking other IPs
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
                ->postJson('/api/admin/auth/login', [
                    'email' => $admin->email,
                    'password' => 'WrongPassword123!',
                ])->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => 'VeryStrongAdminPass#2026!',
            ])->assertStatus(429);

        // Legitimate admin IP stays unlocked
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => 'VeryStrongAdminPass#2026!',
            ])->assertStatus(200);

        // Distinct emails from single IP hit per-IP rate limit (20 per 15 min -> 21st hits 429)
        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.55'])
                ->postJson('/api/admin/auth/login', [
                    'email' => "spray{$i}@example.com",
                    'password' => 'WrongPass123!',
                ])->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.55'])
            ->postJson('/api/admin/auth/login', [
                'email' => 'spray21@example.com',
                'password' => 'WrongPass123!',
            ])->assertStatus(429);
    }

    public function test_a7_trusted_proxies_honor_explicit_proxies_and_prevent_spoofing(): void
    {
        config(['trustedproxy.proxies' => ['10.20.0.5']]);

        // Untrusted client cannot spoof X-Forwarded-For to bypass IP rate limits
        $requestUntrusted = \Illuminate\Http\Request::create('/api/series', 'GET', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.77',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
        ]);
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $this->app->instance('request', $requestUntrusted);
        $capturedUntrustedIp = null;
        \Illuminate\Support\Facades\Route::get('/api/__test-ip', function (\Illuminate\Http\Request $req) use (&$capturedUntrustedIp) {
            $capturedUntrustedIp = $req->ip();
            return response()->json(['ip' => $capturedUntrustedIp]);
        });

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.77',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4',
        ])->getJson('/api/__test-ip')->assertJsonPath('ip', '198.51.100.77');

        // Explicit trusted proxy DOES extract real client IP from X-Forwarded-For
        $this->withServerVariables([
            'REMOTE_ADDR' => '10.20.0.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.42',
        ])->getJson('/api/__test-ip')->assertJsonPath('ip', '203.0.113.42');
    }

    public function test_b3_b4_sec31_c1_c2_review_fixes(): void
    {
        // B3: Private custom-order attachments require admin auth & strip EXIF on upload
        $img = UploadedFile::fake()->image('ref.jpg', 400, 400);
        $customRes = $this->post('/api/custom-orders', [
            'name' => 'Commission Client',
            'email' => 'comm@example.com',
            'character_name' => 'Guts',
            'size_preference' => 'standard',
            'reference_images' => [$img],
        ])->assertStatus(200);

        $cor = CustomOrderRequest::where('reference_number', $customRes->json('reference_number'))->firstOrFail();
        $this->assertCount(1, $cor->reference_images);

        $customer = $this->makeUser('b4@example.com', verified: false);
        Sanctum::actingAs($customer);
        $this->get("/api/admin/custom-orders/{$cor->id}/attachments/0")->assertStatus(403);

        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);
        $this->get("/api/admin/custom-orders/{$cor->id}/attachments/0")->assertStatus(200);

        // B4 + SEC-31: verifyEmail redirects to frontend & pending_email swaps only after verification
        config(['services.frontend.url' => 'https://example.com']);
        $verifyUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id' => $customer->id,
            'hash' => sha1($customer->email),
        ]);
        $verifyRes = $this->get($verifyUrl);
        $verifyRes->assertRedirect('https://example.com/verify-email?verified=1');
        $this->assertTrue($customer->fresh()->hasVerifiedEmail());

        Mail::fake();
        Notification::fake();
        Sanctum::actingAs($customer->fresh());
        $this->putJson('/api/account/profile', [
            'name' => 'Updated Collector',
            'email' => 'changed@example.com',
            'current_password' => 'CollectorPass#2026!',
        ])->assertStatus(200);

        $this->assertEquals('b4@example.com', $customer->fresh()->email);
        $this->assertEquals('changed@example.com', $customer->fresh()->pending_email);

        $swapUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), [
            'id' => $customer->id,
            'hash' => sha1('changed@example.com'),
        ]);
        $this->get($swapUrl)->assertRedirect('https://example.com/verify-email?verified=1&changed=1');
        $this->assertEquals('changed@example.com', $customer->fresh()->email);
        $this->assertNull($customer->fresh()->pending_email);

        // C1: Server-side checkout quote endpoint
        [$product, $variation] = $this->makeVariantProduct(50.0, 200.0, 5);
        Coupon::create([
            'code' => 'PROTO10',
            'type' => 'percent',
            'value' => 10.0,
            'min_order_value' => 50.0,
            'is_active' => true,
        ]);

        $quoteRes = $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_country' => 'IN',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
            'coupon_code' => 'PROTO10',
        ])->assertStatus(200);

        $quoteRes->assertJsonPath('quote.subtotal', 200)
            ->assertJsonPath('quote.discount_amount', 20)
            ->assertJsonPath('quote.cod_charge', 2)
            ->assertJsonPath('quote.total', 182);

        // C2: DatabaseSeeder does not run ProductSeeder outside local env
        $this->artisan('db:seed')->assertSuccessful();
        $this->assertNull(Product::where('slug', 'roronoa-zoro-king-of-hell')->first());
    }
}
