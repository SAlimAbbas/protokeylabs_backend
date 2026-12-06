<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Review;
use App\Models\Setting;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Models\User;
use App\Services\GoogleAuthService;
use App\Services\RazorpayPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityPhase1Test extends TestCase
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

    protected function makeUser(string $email = 'user@example.com', bool $verified = true): User
    {
        return User::create([
            'name' => 'Test Collector',
            'email' => $email,
            'password' => Hash::make('CollectorPass#2026!'),
            'is_active' => true,
            'email_verified_at' => $verified ? now() : null,
        ]);
    }

    protected function makeProduct(float $price = 100.0, int $stock = 10, string $sku = 'PKL-TEST-1'): array
    {
        $product = Product::create([
            'name' => 'Test Statue ' . $sku,
            'slug' => strtolower($sku),
            'short_description' => 'Short desc',
            'description' => 'Long desc',
            'price' => $price,
            'sku' => $sku,
            'stock_qty' => $stock,
            'is_active' => true,
        ]);

        $variation = ProductVariation::create([
            'product_id' => $product->id,
            'scale' => '1/6',
            'scale_label' => '1/6 Scale',
            'height_cm' => 25.0,
            'price' => $price,
            'sku' => $sku . '-16',
            'stock_qty' => $stock,
            'is_default' => true,
            'sort_order' => 0,
        ]);

        return [$product, $variation];
    }

    public function test_sec01_demo_admin_header_is_rejected_with_401_and_customer_token_gets_403(): void
    {
        $this->makeAdmin();

        $this->withHeaders(['X-Demo-Admin' => 'true'])
            ->getJson('/api/admin/stats')
            ->assertStatus(401);

        $customer = $this->makeUser();
        Sanctum::actingAs($customer);

        $this->getJson('/api/admin/stats')
            ->assertStatus(403);
    }

    public function test_sec02_and_sec24_settings_never_return_secrets_and_reject_secret_updates(): void
    {
        config([
            'services.razorpay.key' => 'rzp_test_env_only',
            'services.razorpay.secret' => 'rzp_secret_env_only',
            'services.cloudinary.api_secret' => 'cld_secret_env_only',
            'services.google.client_secret' => 'google_secret_env_only',
        ]);

        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/settings')->assertStatus(200);
        $rawContent = $response->getContent();

        $this->assertStringNotContainsString('rzp_secret_env_only', $rawContent);
        $this->assertStringNotContainsString('cld_secret_env_only', $rawContent);
        $this->assertStringNotContainsString('google_secret_env_only', $rawContent);
        $response->assertJsonMissingPath('settings.razorpay_key_secret')
            ->assertJsonMissingPath('settings.cloudinary_api_secret')
            ->assertJsonMissingPath('settings.google_client_secret')
            ->assertJsonPath('settings.integrations.razorpay_configured', true);

        $this->postJson('/api/admin/settings', [
            'store_name' => 'ProtoKeyLabs Updated',
            'razorpay_key_secret' => 'injected_secret',
            'cloudinary_api_secret' => 'injected_cld',
        ])->assertStatus(200);

        $this->assertDatabaseMissing('settings', ['key' => 'razorpay_key_secret']);
        $this->assertDatabaseMissing('settings', ['key' => 'cloudinary_api_secret']);
        $this->assertDatabaseHas('settings', ['key' => 'store_name', 'value' => 'ProtoKeyLabs Updated']);
    }

    public function test_sec03_and_sec19_web_reset_route_removed_guest_order_requires_signature_and_invoice_is_owner_only(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('other@example.com');

        $this->post('/reset-password', [
            'token' => 'fake',
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertStatus(404);

        $order = Order::create([
            'user_id' => $user->id,
            'status' => 'confirmed',
            'payment_status' => 'pending',
            'payment_method' => 'cod',
            'subtotal' => 50,
            'total' => 50,
            'shipping_name' => 'Test',
            'shipping_phone' => '9999999999',
            'shipping_address_line1' => '123 Street',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);

        // Random non-sequential order number format PKL-YYYYMMDD-XXXXXXXX
        $this->assertMatchesRegularExpression('/^PKL-\d{8}-[A-F0-9]{8}$/', $order->order_number);

        // Unsigned guest order lookup rejected
        $this->getJson("/api/orders/guest/{$order->order_number}")->assertStatus(403);

        // Signed guest order lookup succeeds
        $signedUrl = URL::temporarySignedRoute('api.orders.guest', now()->addMinutes(10), ['orderNumber' => $order->order_number]);
        $this->getJson($signedUrl)->assertStatus(200)->assertJsonPath('order.order_number', $order->order_number);

        // Other customer cannot download invoice
        Sanctum::actingAs($other);
        $this->get("/api/account/orders/{$order->order_number}/invoice")->assertStatus(404);

        // Owner can download invoice
        Sanctum::actingAs($user);
        $this->get("/api/account/orders/{$order->order_number}/invoice")
            ->assertStatus(200)
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_sec04_razorpay_fails_closed_when_unconfigured_or_disabled(): void
    {
        config([
            'services.razorpay.key' => null,
            'services.razorpay.secret' => null,
            'services.razorpay.online_enabled' => false,
        ]);

        $svc = new RazorpayPaymentService();
        $this->assertFalse($svc->isConfigured());
        $this->assertFalse($svc->isOnlineEnabled());
        $this->assertFalse($svc->verifyPaymentSignature('ord_1', 'pay_1', 'sig_1'));
        $this->assertNull($svc->refundPayment('pay_1', 50.0));

        $this->expectException(\RuntimeException::class);
        $svc->createRazorpayOrder(100.0, 'PKL-TEST');
    }

    public function test_sec05_verify_payment_enforces_matching_razorpay_order_amount_currency_and_does_not_mark_failed_on_bad_sig(): void
    {
        config(['services.razorpay.currency' => 'INR']);

        $mockPaymentSvc = $this->createMock(RazorpayPaymentService::class);
        $mockPaymentSvc->method('getCurrency')->willReturn('INR');
        $mockPaymentSvc->method('verifyPaymentSignature')->willReturnCallback(
            fn ($oid, $pid, $sig) => $sig === 'valid_sig'
        );
        $mockPaymentSvc->method('fetchPayment')->willReturnCallback(function ($pid) {
            if ($pid === 'pay_wrong_amount') {
                return ['id' => $pid, 'order_id' => 'rzp_ord_1', 'amount' => 100, 'currency' => 'INR', 'status' => 'captured', 'captured' => true];
            }
            return ['id' => $pid, 'order_id' => 'rzp_ord_1', 'amount' => 10999, 'currency' => 'INR', 'status' => 'captured', 'captured' => true];
        });
        $this->app->instance(RazorpayPaymentService::class, $mockPaymentSvc);

        $order = Order::create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'razorpay',
            'razorpay_order_id' => 'rzp_ord_1',
            'subtotal' => 100.00,
            'shipping_charge' => 9.99,
            'total' => 109.99,
            'guest_email' => 'buyer@example.com',
            'shipping_name' => 'Buyer',
            'shipping_phone' => '9999999999',
            'shipping_address_line1' => '123 Street',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);

        // Mismatched razorpay_order_id rejected
        $this->postJson('/api/payment/verify', [
            'order_number' => $order->order_number,
            'razorpay_order_id' => 'rzp_ord_other',
            'razorpay_payment_id' => 'pay_1',
            'razorpay_signature' => 'valid_sig',
        ])->assertStatus(422);

        // Bad signature rejected without changing payment_status to failed
        $this->postJson('/api/payment/verify', [
            'order_number' => $order->order_number,
            'razorpay_order_id' => 'rzp_ord_1',
            'razorpay_payment_id' => 'pay_1',
            'razorpay_signature' => 'bad_sig',
        ])->assertStatus(400);
        $this->assertEquals('pending', $order->fresh()->payment_status);

        // Wrong captured amount rejected
        $this->postJson('/api/payment/verify', [
            'order_number' => $order->order_number,
            'razorpay_order_id' => 'rzp_ord_1',
            'razorpay_payment_id' => 'pay_wrong_amount',
            'razorpay_signature' => 'valid_sig',
        ])->assertStatus(422);
        $this->assertEquals('pending', $order->fresh()->payment_status);

        // Valid verification succeeds & is idempotent
        $this->postJson('/api/payment/verify', [
            'order_number' => $order->order_number,
            'razorpay_order_id' => 'rzp_ord_1',
            'razorpay_payment_id' => 'pay_good',
            'razorpay_signature' => 'valid_sig',
        ])->assertStatus(200);
        $this->assertEquals('paid', $order->fresh()->payment_status);

        $this->postJson('/api/payment/verify', [
            'order_number' => $order->order_number,
            'razorpay_order_id' => 'rzp_ord_1',
            'razorpay_payment_id' => 'pay_good',
            'razorpay_signature' => 'valid_sig',
        ])->assertStatus(200);
    }

    public function test_sec06_webhook_rejects_unsigned_stops_replays_and_preserves_paid_orders(): void
    {
        config([
            'services.razorpay.webhook_secret' => 'whsec_test_12345',
            'services.razorpay.currency' => 'INR',
        ]);

        $order = Order::create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'razorpay',
            'razorpay_order_id' => 'rzp_wh_ord_1',
            'subtotal' => 50.00,
            'total' => 50.00,
            'guest_email' => 'wh@example.com',
            'shipping_name' => 'Buyer',
            'shipping_phone' => '9999999999',
            'shipping_address_line1' => '123 Street',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);

        $payload = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_wh_1',
                        'order_id' => 'rzp_wh_ord_1',
                        'amount' => 5000,
                        'currency' => 'INR',
                    ],
                ],
            ],
        ]);

        // Unsigned rejected
        $this->postJson('/api/webhooks/razorpay', json_decode($payload, true))->assertStatus(401);

        // Signed accepted
        $sig = hash_hmac('sha256', $payload, 'whsec_test_12345');
        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig,
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_1',
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertStatus(200)->assertJsonPath('status', 'ok');

        $this->assertEquals('paid', $order->fresh()->payment_status);

        // Replay ignored
        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'HTTP_X_RAZORPAY_SIGNATURE' => $sig,
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_1',
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertStatus(200)->assertJsonPath('status', 'duplicate_ignored');

        // Subsequent payment.failed must not overwrite paid
        $failedPayload = json_encode([
            'event' => 'payment.failed',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_wh_fail',
                        'order_id' => 'rzp_wh_ord_1',
                    ],
                ],
            ],
        ]);
        $failedSig = hash_hmac('sha256', $failedPayload, 'whsec_test_12345');
        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'HTTP_X_RAZORPAY_SIGNATURE' => $failedSig,
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_2',
            'CONTENT_TYPE' => 'application/json',
        ], $failedPayload)->assertStatus(200);

        $this->assertEquals('paid', $order->fresh()->payment_status);
    }

    public function test_sec07_foreign_variation_id_rejected_in_checkout_and_cart(): void
    {
        [$prodA, $varA] = $this->makeProduct(200.0, 5, 'PKL-A');
        [$prodB, $varB] = $this->makeProduct(10.0, 5, 'PKL-B');

        // Foreign variation on checkout -> 422
        $this->postJson('/api/checkout', [
            'items' => [
                ['product_id' => $prodA->id, 'variation_id' => $varB->id, 'qty' => 1],
            ],
            'shipping_email' => 'guest@example.com',
            'shipping_name' => 'Guest',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(422);

        // Foreign variation on cart add & sync -> 422
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/account/cart/add', [
            'product_id' => $prodA->id,
            'variation_id' => $varB->id,
            'qty' => 1,
        ])->assertStatus(422);

        $this->postJson('/api/account/cart/sync', [
            'items' => [
                ['product_id' => $prodA->id, 'variation_id' => $varB->id, 'qty' => 1],
            ],
        ])->assertStatus(422);
    }

    public function test_sec08_sec09_sec14_demo_google_and_foreign_token_rejected_oauth_state_single_use(): void
    {
        $mockGoogle = $this->createMock(GoogleAuthService::class);
        $mockGoogle->method('isConfigured')->willReturn(true);
        $mockGoogle->method('getClientId')->willReturn('real-client-id');
        $mockGoogle->method('verifyIdToken')->willReturnCallback(function ($tok) {
            if ($tok === 'foreign_aud_token') {
                return null;
            }
            if ($tok === 'valid_new_collector') {
                return [
                    'sub' => 'google_sub_new_999',
                    'email' => 'newgoogle@example.com',
                    'email_verified' => true,
                    'name' => 'New Collector',
                    'picture' => null,
                ];
            }
            return [
                'sub' => 'google_sub_123',
                'email' => 'unverified@example.com',
                'email_verified' => true,
                'name' => 'Test',
                'picture' => null,
            ];
        });
        $this->app->instance(GoogleAuthService::class, $mockGoogle);

        $this->postJson('/api/auth/google', ['is_demo' => true])->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'collector.saiyan@gmail.com']);

        $this->postJson('/api/auth/google', ['credential' => 'foreign_aud_token'])->assertStatus(401);

        // Unverified existing email cannot be hijacked via Google login
        $this->makeUser('unverified@example.com', verified: false);
        $this->postJson('/api/auth/google', ['credential' => 'valid_for_unverified'])->assertStatus(409);

        // Invalid OAuth state rejected in callback
        $res = $this->get('/api/auth/google/callback?state=forged_state&code=abc');
        $res->assertRedirect();
        $this->assertStringContainsString('error=invalid_state', $res->headers->get('Location'));

        // Valid OAuth exchange code bound to browser nonce cookie works once and cannot be replayed
        $newUser = $this->makeUser('oauth_exchange@example.com');
        $nonce = 'test_nonce_secret_value_123';
        Cache::put('oauth_exchange:test_code_123', [
            'user_id' => $newUser->id,
            'nonce_hash' => hash('sha256', $nonce),
        ], now()->addSeconds(60));
        $this->withCredentials()
            ->withUnencryptedCookie('pkl_oauth_nonce', $nonce)
            ->postJson('/api/auth/google/exchange', ['code' => 'test_code_123'])
            ->assertStatus(200)
            ->assertJsonPath('user.email', 'oauth_exchange@example.com');
        $this->withCredentials()
            ->withUnencryptedCookie('pkl_oauth_nonce', $nonce)
            ->postJson('/api/auth/google/exchange', ['code' => 'test_code_123'])
            ->assertStatus(401);
    }

    public function test_sec10_public_product_endpoint_never_leaks_reviewer_email_or_phone(): void
    {
        [$product] = $this->makeProduct(99.0, 5, 'PKL-PUB');
        $user = $this->makeUser('secret-reviewer@example.com');
        $user->update(['phone' => '+919998887776', 'google_id' => 'g_secret_99']);

        Review::create([
            'product_id' => $product->id,
            'user_id' => $user->id,
            'rating' => 5,
            'title' => 'Great',
            'body' => 'Very detailed sculpt.',
            'is_approved' => true,
        ]);

        $response = $this->getJson("/api/products/{$product->slug}")->assertStatus(200);
        $raw = $response->getContent();

        $this->assertStringNotContainsString('secret-reviewer@example.com', $raw);
        $this->assertStringNotContainsString('+919998887776', $raw);
        $this->assertStringNotContainsString('g_secret_99', $raw);
        $response->assertJsonPath('product.reviews.0.user.name', 'Test Collector');
    }

    public function test_sec12_and_sec13_password_reset_expiry_no_reset_url_and_token_revocation(): void
    {
        Notification::fake();

        $user = $this->makeUser('resetme@example.com');
        $tokenObj = $user->createToken('test-device');

        // Forgot password returns identical message and never returns reset_url
        $r1 = $this->postJson('/api/auth/forgot-password', ['email' => 'resetme@example.com'])->assertStatus(200);
        $r1->assertJsonMissingPath('reset_url');

        $r2 = $this->postJson('/api/auth/forgot-password', ['email' => 'nonexistent@example.com'])->assertStatus(200);
        $this->assertEquals($r1->json('message'), $r2->json('message'));

        // Wrong token rejected
        $this->postJson('/api/auth/reset-password', [
            'email' => 'resetme@example.com',
            'token' => 'wrong-token',
            'password' => 'NewStrongPass#2026',
            'password_confirmation' => 'NewStrongPass#2026',
        ])->assertStatus(400);

        // Expired token rejected (70 minutes ago)
        $rawToken = Password::broker()->createToken($user);
        DB::table('password_reset_tokens')
            ->where('email', 'resetme@example.com')
            ->update(['created_at' => now()->subMinutes(70)]);

        $this->postJson('/api/auth/reset-password', [
            'email' => 'resetme@example.com',
            'token' => $rawToken,
            'password' => 'NewStrongPass#2026',
            'password_confirmation' => 'NewStrongPass#2026',
        ])->assertStatus(400);

        // Fresh token resets password and revokes Sanctum tokens & increments auth_version
        Cache::flush();
        $freshToken = Password::broker()->createToken($user);
        $oldVersion = (int) $user->fresh()->auth_version;
        $this->postJson('/api/auth/reset-password', [
            'email' => 'resetme@example.com',
            'token' => $freshToken,
            'password' => 'NewStrongPass#2026',
            'password_confirmation' => 'NewStrongPass#2026',
        ])->assertStatus(200);

        $this->assertEquals($oldVersion + 1, $user->fresh()->auth_version);
        $this->assertCount(0, $user->fresh()->tokens);
    }

    public function test_sec15_rate_limits_return_429(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => 'brute@example.com',
                'password' => 'wrong',
            ])->assertStatus(401);
        }

        $this->postJson('/api/auth/login', [
            'email' => 'brute@example.com',
            'password' => 'wrong',
        ])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_sec16_reviews_require_verified_user_not_auto_approved_and_prevent_duplicate_500(): void
    {
        [$product] = $this->makeProduct(75.0, 5, 'PKL-REV');

        // Guest rejected
        $this->postJson("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'body' => 'Nice!',
        ])->assertStatus(401);

        // Unverified user rejected
        $unverified = $this->makeUser('unv@example.com', verified: false);
        Sanctum::actingAs($unverified);
        $this->postJson("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'body' => 'Nice!',
        ])->assertStatus(403);

        // Verified user WITHOUT delivered order is rejected (403)
        $verified = $this->makeUser('ver@example.com', verified: true);
        Sanctum::actingAs($verified);
        $this->postJson("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'body' => 'Amazing finish!',
        ])->assertStatus(403);

        // Verified user WITH delivered order succeeds with is_approved=false; duplicate returns 422 cleanly
        $delivered = Order::create([
            'order_number' => 'PKL-SEC16-DEL',
            'user_id' => $verified->id,
            'status' => 'delivered',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'subtotal' => 75,
            'total' => 75,
            'shipping_name' => 'Ver Collector',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '100 Main St',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);
        OrderItem::create([
            'order_id' => $delivered->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'scale' => '1/6',
            'product_sku' => $product->sku,
            'product_image' => '',
            'product_series' => 'Test',
            'price' => 75,
            'qty' => 1,
            'subtotal' => 75,
        ]);

        $this->postJson("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'body' => 'Amazing finish!',
        ])->assertStatus(200)->assertJsonPath('review.is_verified_buyer', true);

        $this->assertDatabaseHas('reviews', [
            'product_id' => $product->id,
            'user_id' => $verified->id,
            'order_id' => $delivered->id,
            'is_approved' => false,
        ]);

        $this->postJson("/api/products/{$product->id}/reviews", [
            'rating' => 4,
            'body' => 'Second try',
        ])->assertStatus(422);
    }

    public function test_sec17_sec18_stock_merge_variation_decrement_expiry_double_cancel_and_status_history(): void
    {
        [$product, $variation] = $this->makeProduct(100.0, 5, 'PKL-STK');

        // Split lines totaling 6 > 5 stock must fail
        $this->postJson('/api/checkout', [
            'items' => [
                ['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 3],
                ['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 3],
            ],
            'shipping_email' => 'split@example.com',
            'shipping_name' => 'Split',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(422);

        $user = $this->makeUser('buyer@example.com');
        Sanctum::actingAs($user);

        // Order 2 units
        $res = $this->postJson('/api/checkout', [
            'items' => [
                ['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 2],
            ],
            'shipping_name' => 'Buyer',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(200);

        $this->assertEquals(3, $product->fresh()->stock_qty);
        $this->assertEquals(3, $variation->fresh()->stock_qty);

        $orderNumber = $res->json('order_number');
        $order = Order::where('order_number', $orderNumber)->firstOrFail();

        // Cancel once succeeds; second cancel fails -> stock restored only once
        $this->postJson("/api/account/orders/{$orderNumber}/cancel")->assertStatus(200);
        $this->postJson("/api/account/orders/{$orderNumber}/cancel")->assertStatus(400);

        $this->assertEquals(5, $product->fresh()->stock_qty);
        $this->assertEquals(5, $variation->fresh()->stock_qty);

        // Verify no duplicate status history rows on valid admin status transition
        $activeOrder = Order::create([
            'user_id' => $user->id,
            'status' => 'confirmed',
            'payment_status' => 'pending',
            'payment_method' => 'cod',
            'subtotal' => 100.00,
            'discount_amount' => 0.00,
            'shipping_charge' => 0.00,
            'tax_amount' => 0.00,
            'total' => 102.00,
            'cod_charge' => 2.00,
            'shipping_name' => 'Collector',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '221B Collector St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);
        $this->putJson("/api/admin/orders/{$activeOrder->id}/status", ['status' => 'processing'])->assertStatus(200);
        $this->assertEquals(1, OrderStatusHistory::where('order_id', $activeOrder->id)->where('to_status', 'processing')->count());

        // Verify product update preserves existing variation ID
        $this->putJson("/api/admin/products/{$product->id}", [
            'name' => $product->name,
            'price' => 110.0,
            'short_description' => 'Updated short',
            'description' => 'Updated long',
            'stock_qty' => 8,
            'variations' => [
                ['id' => $variation->id, 'scale' => '1/6', 'price' => 110.0, 'stock_qty' => 8],
            ],
        ])->assertStatus(200);
        $this->assertEquals($variation->id, $product->variations()->first()->id);
        $this->assertEquals(110.0, $variation->fresh()->price);
    }

    public function test_sec22_sec23_sec26_sec30_sec32_cloudinary_pagination_headers_and_audit(): void
    {
        $admin = $this->makeAdmin();

        $this->postJson('/api/admin/auth/login', [
            'email' => $admin->email,
            'password' => 'WrongPassword!',
        ])->assertStatus(401);

        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.login.failed']);

        Sanctum::actingAs($admin);

        // Folder traversal / invalid folder rejected
        config([
            'services.cloudinary.cloud_name' => 'demo_cloud',
            'services.cloudinary.api_key' => 'demo_key',
            'services.cloudinary.api_secret' => 'demo_secret',
        ]);

        $this->postJson('/api/admin/media/cloudinary-signature', [
            'params' => ['folder' => '../../evil', 'timestamp' => time()],
        ])->assertStatus(422);

        // per_page clamped & security headers present
        $prodRes = $this->getJson('/api/products?per_page=100000')->assertStatus(200);
        $this->assertEquals(48, $prodRes->json('products.per_page'));

        $prodRes->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeaderMissing('X-XSS-Protection');
    }

    public function test_sec17_expiry_guest_coupon_limit_cod_toggle_and_sec31_email_change_deactivation(): void
    {
        [$product, $variation] = $this->makeProduct(100.0, 5, 'PKL-EXP');

        $coupon = Coupon::create([
            'code' => 'ONCEPERGUEST',
            'type' => 'fixed',
            'value' => 10.0,
            'usage_limit' => 10,
            'usage_limit_per_user' => 1,
            'used_count' => 0,
            'is_active' => true,
        ]);

        // First guest order with coupon succeeds
        $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'coupon_code' => 'ONCEPERGUEST',
            'shipping_email' => 'repeat@example.com',
            'shipping_name' => 'Repeat Buyer',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(200);

        $this->assertEquals(1, $coupon->fresh()->used_count);

        // Second guest order with same email + coupon rejected
        $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'coupon_code' => 'ONCEPERGUEST',
            'shipping_email' => 'repeat@example.com',
            'shipping_name' => 'Repeat Buyer',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(422);

        // Unpaid Razorpay order expiration restores stock & coupon usage
        $expiredOrder = Order::create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'razorpay',
            'subtotal' => 100,
            'total' => 100,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'guest_email' => 'exp@example.com',
            'shipping_name' => 'Exp',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'expires_at' => now()->subMinutes(5),
        ]);
        OrderItem::create([
            'order_id' => $expiredOrder->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'product_name' => $product->name,
            'scale' => '1/6',
            'product_sku' => $product->sku,
            'product_image' => '',
            'product_series' => 'Test',
            'price' => 100,
            'qty' => 1,
            'subtotal' => 100,
        ]);
        $product->decrement('stock_qty', 1);
        $variation->decrement('stock_qty', 1);
        $coupon->increment('used_count');

        $this->artisan('orders:expire-unpaid')->assertExitCode(0);
        $this->assertEquals('cancelled', $expiredOrder->fresh()->status);
        $this->assertEquals(4, $product->fresh()->stock_qty);
        $this->assertEquals(4, $variation->fresh()->stock_qty);
        $this->assertEquals(1, $coupon->fresh()->used_count);

        // COD disabled enforcement
        Setting::create(['key' => 'cod_enabled', 'value' => '0', 'group' => 'payments', 'is_encrypted' => false]);
        $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_email' => 'nocod@example.com',
            'shipping_name' => 'No COD',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(422);

        // SEC-31 profile email change requires current_password & resets verification
        Mail::fake();
        Notification::fake();
        $user = $this->makeUser('oldmail@example.com');
        Sanctum::actingAs($user);

        $this->putJson('/api/account/profile', [
            'name' => 'Test Collector',
            'email' => 'newmail@example.com',
        ])->assertStatus(422);

        $this->putJson('/api/account/profile', [
            'name' => 'Test Collector',
            'email' => 'newmail@example.com',
            'current_password' => 'CollectorPass#2026!',
        ])->assertStatus(200);

        // Current email remains unchanged & verified while new email sits in pending_email until verified
        $this->assertEquals('oldmail@example.com', $user->fresh()->email);
        $this->assertEquals('newmail@example.com', $user->fresh()->pending_email);
        $this->assertNotNull($user->fresh()->email_verified_at);

        // Admin deactivating customer revokes tokens & increments auth_version
        $user->createToken('device-1');
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);
        $this->patchJson("/api/admin/customers/{$user->id}/toggle-active")->assertStatus(200);

        $this->assertFalse($user->fresh()->is_active);
        $this->assertCount(0, $user->fresh()->tokens);
    }

    public function test_sec12_session_auth_version_sec18_failed_refund_sec22_uploads_and_sec26_search_escaping(): void
    {
        // SEC-12: Stale session cookie with mismatched auth_version is rejected with 401
        $user = $this->makeUser('sessioncheck@example.com');
        $this->withHeader('Referer', 'http://localhost:3000')
            ->postJson('/api/auth/login', [
                'email' => 'sessioncheck@example.com',
                'password' => 'CollectorPass#2026!',
            ])->assertStatus(200);

        $this->withHeader('Referer', 'http://localhost:3000')
            ->getJson('/api/auth/me')
            ->assertStatus(200);

        $user->forceFill(['auth_version' => 2])->save();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Referer', 'http://localhost:3000')
            ->getJson('/api/auth/me')
            ->assertStatus(401);
    }

    public function test_sec18_failed_refund_sec22_uploads_and_sec26_search_escaping(): void
    {
        // SEC-18: Failed refund leaves payment_status as paid (not refunded)
        $mockPay = $this->createMock(RazorpayPaymentService::class);
        $mockPay->method('refundPayment')->willReturn(null);
        $this->app->instance(RazorpayPaymentService::class, $mockPay);

        [$product] = $this->makeProduct(50.0, 5, 'PKL-RFN');
        $buyer = $this->makeUser('refund@example.com');
        $paidOrder = Order::create([
            'user_id' => $buyer->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'razorpay',
            'razorpay_order_id' => 'rzp_ord_ref_1',
            'razorpay_payment_id' => 'pay_ref_1',
            'subtotal' => 50,
            'total' => 50,
            'shipping_name' => 'Buyer',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '123 Road',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);
        OrderItem::create([
            'order_id' => $paidOrder->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'scale' => '1/6',
            'product_sku' => $product->sku,
            'product_image' => '',
            'product_series' => 'Test',
            'price' => 50,
            'qty' => 1,
            'subtotal' => 50,
        ]);

        Sanctum::actingAs($buyer);
        $this->postJson("/api/account/orders/{$paidOrder->order_number}/cancel")->assertStatus(200);
        $this->assertEquals('paid', $paidOrder->fresh()->payment_status);
        $this->assertNull($paidOrder->fresh()->refund_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.refund_failed', 'target_id' => $paidOrder->id]);

        // SEC-22: Custom order rejects more than 5 reference images; admin upload rejects disallowed mime/folder
        $files = [];
        for ($i = 0; $i < 6; $i++) {
            $files[] = UploadedFile::fake()->image("ref{$i}.jpg");
        }
        $this->post('/api/custom-orders', [
            'name' => 'Collector',
            'email' => 'collector@example.com',
            'character_name' => 'Goku',
            'size_preference' => 'standard',
            'reference_images' => $files,
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin);
        $this->post('/api/admin/media/upload', [
            'file' => UploadedFile::fake()->create('evil.php', 10, 'application/x-php'),
            'folder' => 'protokeylabs/products',
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // SEC-26: Wildcard % in search does not match unrelated products
        $this->getJson('/api/products?q=' . urlencode('%'))
            ->assertStatus(200)
            ->assertJsonCount(0, 'products.data');
    }
}
