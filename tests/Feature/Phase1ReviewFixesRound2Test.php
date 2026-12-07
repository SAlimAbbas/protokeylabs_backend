<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Models\User;
use App\Services\GoogleAuthService;
use App\Services\RazorpayPaymentService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase1ReviewFixesRound2Test extends TestCase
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

    protected function makeAdmin(string $email = 'admin2@protokeylab.com'): AdminUser
    {
        return AdminUser::create([
            'name' => 'Admin Round 2',
            'email' => $email,
            'password' => Hash::make('VeryStrongAdminPass#2026!'),
            'is_super_admin' => true,
        ]);
    }

    protected function makeVariantProduct(float $basePrice = 50.0, float $varPrice = 180.0, int $stock = 5): array
    {
        $product = Product::create([
            'name' => 'Round 2 Figure',
            'slug' => 'round-2-figure-' . uniqid(),
            'short_description' => 'Hand sculpted resin',
            'description' => 'Detailed hand painted statue',
            'price' => $basePrice,
            'sku' => 'PKL-R2-' . uniqid(),
            'stock_qty' => $stock,
            'is_active' => true,
        ]);

        $variation = ProductVariation::create([
            'product_id' => $product->id,
            'scale' => '1/6',
            'scale_label' => '1/6 Collector Scale',
            'height_cm' => 30.0,
            'price' => $varPrice,
            'sku' => 'PKL-R2-16-' . uniqid(),
            'stock_qty' => $stock,
            'is_default' => true,
        ]);

        return [$product, $variation];
    }

    public function test_item1_quote_limiter_does_not_block_checkout_or_payment_verify(): void
    {
        [$product, $variation] = $this->makeVariantProduct(50.0, 180.0, 10);

        // Fire 20 quote calls (would have completely exhausted old shared 10/10min checkout limiter)
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/checkout/quote', [
                'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
                'shipping_method' => 'standard',
                'payment_method' => 'cod',
                'email' => 'guestbuyer@example.com',
            ])->assertStatus(200);
        }

        // Real checkout immediately afterwards MUST still succeed (200)
        $res = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Guest Collector',
            'shipping_email' => 'guestbuyer@example.com',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '123 Resin St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(200);

        $this->assertNotEmpty($res->json('order_number'));
    }

    public function test_item2_newly_registered_user_and_google_user_stay_signed_in_via_real_session(): void
    {
        Notification::fake();

        config(['sanctum.stateful' => ['localhost', 'localhost:3000', '127.0.0.1']]);

        // Test register -> immediate /api/auth/me using real session (no actingAs)
        $registerRes = $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->postJson('/api/auth/register', [
                'name' => 'Fresh Collector',
                'email' => 'freshcollector@example.com',
                'password' => 'CollectorPass#2026!',
                'password_confirmation' => 'CollectorPass#2026!',
                'phone' => '+919876543210',
            ]);

        $registerRes->assertStatus(200)
            ->assertJsonPath('user.email', 'freshcollector@example.com');
        $this->assertEquals(1, session('user_auth_version'));

        // Clear cached in-memory guard so next request reloads user from DB (fails on 52557b2 where session held 0 vs DB 1)
        $this->app['auth']->forgetGuards();

        $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->getJson('/api/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('user.email', 'freshcollector@example.com');

        // Also verify brand-new Google user stays signed in via real session across reloaded guard
        $this->postJson('/api/auth/logout')->assertStatus(200);
        $this->app['auth']->forgetGuards();

        $googleMock = $this->createMock(GoogleAuthService::class);
        $googleMock->method('verifyIdToken')->willReturn([
            'sub' => 'google_new_user_r2',
            'email' => 'freshgoogle@example.com',
            'name' => 'Fresh Google User',
            'picture' => null,
        ]);
        $this->app->instance(GoogleAuthService::class, $googleMock);

        $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->postJson('/api/auth/google', ['credential' => 'valid_id_token'])
            ->assertStatus(200)
            ->assertJsonPath('user.email', 'freshgoogle@example.com');
        $this->assertEquals(1, session('user_auth_version'));

        $this->app['auth']->forgetGuards();

        $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->getJson('/api/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('user.email', 'freshgoogle@example.com');
    }

    public function test_item3_failed_payment_expires_and_late_capture_records_payment_and_refunds_or_flags(): void
    {
        config(['services.razorpay.webhook_secret' => 'whsec_r2_item3']);

        $mock = $this->createMock(RazorpayPaymentService::class);
        $mock->method('isOnlineEnabled')->willReturn(true);
        $mock->method('getKeyId')->willReturn('rzp_test_key');
        $mock->method('getCurrency')->willReturn('INR');
        $mock->method('verifyWebhookSignature')->willReturnCallback(
            fn (string $raw, ?string $sig): bool => $sig !== null && hash_equals(hash_hmac('sha256', $raw, 'whsec_r2_item3'), $sig)
        );
        $mock->method('createRazorpayOrder')->willReturnOnConsecutiveCalls('order_rzp_fail_1', 'order_rzp_fail_2');
        $mock->expects($this->exactly(2))
            ->method('refundPayment')
            ->willReturnOnConsecutiveCalls('rfnd_after_fail_1', null);
        $this->app->instance(RazorpayPaymentService::class, $mock);
        \App\Models\CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 1.0, 'fetched_at' => now()]);

        [$product, $variation] = $this->makeVariantProduct(50.0, 120.0, 5);
        $user = User::create([
            'name' => 'Fail Buyer',
            'email' => 'failbuyer@example.com',
            'password' => Hash::make('CollectorPass#2026!'),
            'email_verified_at' => now(),
        ]);
        Sanctum::actingAs($user);

        // Order 1: payment fails -> expires -> late retry captured -> auto-refunded
        $res1 = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 2]],
            'shipping_name' => 'Fail Buyer',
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

        // Webhook payment.failed transitions payment_status to failed
        $failPayload = json_encode([
            'event' => 'payment.failed',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_failed_1', 'order_id' => 'order_rzp_fail_1']]],
        ]);
        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $failPayload, 'whsec_r2_item3'),
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_fail_1',
        ], $failPayload)->assertStatus(200);

        $this->assertEquals('failed', $order1->fresh()->payment_status);

        // Expire order1 -> must cancel and release stock even with payment_status = failed
        DB::table('orders')->where('id', $order1->id)->update(['expires_at' => now()->subMinutes(5)]);
        Artisan::call('orders:expire-unpaid');

        $this->assertEquals('cancelled', $order1->fresh()->status);
        $this->assertEquals(5, $variation->fresh()->stock_qty);

        // Late retry captured webhook arrives -> must save payment ID & auto-refund
        $capPayload1 = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_retry_after_fail_1',
                        'order_id' => 'order_rzp_fail_1',
                        'amount' => (int) round(((float) $order1->total) * 100),
                        'currency' => 'INR',
                        'status' => 'captured',
                    ],
                ],
            ],
        ]);
        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $capPayload1, 'whsec_r2_item3'),
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_cap_after_fail_1',
        ], $capPayload1)->assertStatus(200);

        $fresh1 = $order1->fresh();
        $this->assertEquals('cancelled', $fresh1->status);
        $this->assertEquals('refunded', $fresh1->payment_status);
        $this->assertEquals('pay_retry_after_fail_1', $fresh1->razorpay_payment_id);
        $this->assertEquals('rfnd_after_fail_1', $fresh1->refund_id);
        $this->assertEquals(5, $variation->fresh()->stock_qty);

        // Order 2: failed -> cancelled -> captured retry when refund fails -> saves payment ID & needs_refund=true
        $res2 = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Fail Buyer 2',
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
        $order2->update(['payment_status' => 'failed']);
        DB::table('orders')->where('id', $order2->id)->update(['expires_at' => now()->subMinutes(5)]);
        Artisan::call('orders:expire-unpaid');

        $capPayload2 = json_encode([
            'event' => 'payment.captured',
            'payload' => [
                'payment' => [
                    'entity' => [
                        'id' => 'pay_retry_after_fail_2',
                        'order_id' => 'order_rzp_fail_2',
                        'amount' => (int) round(((float) $order2->total) * 100),
                        'currency' => 'INR',
                        'status' => 'captured',
                    ],
                ],
            ],
        ]);
        $this->call('POST', '/api/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $capPayload2, 'whsec_r2_item3'),
            'HTTP_X_RAZORPAY_EVENT_ID' => 'evt_cap_after_fail_2',
        ], $capPayload2)->assertStatus(200);

        $fresh2 = $order2->fresh();
        $this->assertEquals('cancelled', $fresh2->status);
        $this->assertEquals('pay_retry_after_fail_2', $fresh2->razorpay_payment_id);
        $this->assertTrue((bool) ($fresh2->payment_data['needs_refund'] ?? false));
    }

    public function test_item4_and_item5_admin_cannot_advance_unpaid_online_order_or_retry_refund_on_healthy_order(): void
    {
        $mock = $this->createMock(RazorpayPaymentService::class);
        $mock->method('isOnlineEnabled')->willReturn(true);
        $mock->method('getKeyId')->willReturn('rzp_test_key');
        $mock->method('getCurrency')->willReturn('INR');
        $mock->method('createRazorpayOrder')->willReturn('order_rzp_unpaid_4');
        $mock->expects($this->never())->method('refundPayment');
        $this->app->instance(RazorpayPaymentService::class, $mock);
        \App\Models\CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 1.0, 'fetched_at' => now()]);

        [$product, $variation] = $this->makeVariantProduct(50.0, 120.0, 5);
        $user = User::create([
            'name' => 'Online Buyer',
            'email' => 'onlinebuyer4@example.com',
            'password' => Hash::make('CollectorPass#2026!'),
            'email_verified_at' => now(),
        ]);

        Sanctum::actingAs($user);
        $res = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Online Buyer',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'razorpay',
        ])->assertStatus(200);
        $unpaidOrder = Order::where('order_number', $res->json('order_number'))->firstOrFail();

        $admin = $this->makeAdmin('guard@protokeylab.com');
        Sanctum::actingAs($admin);

        // Item 4: Admin cannot move unpaid online order forward via status or tracking
        $this->putJson("/api/admin/orders/{$unpaidOrder->id}/status", ['status' => 'confirmed'])->assertStatus(422);
        $this->putJson("/api/admin/orders/{$unpaidOrder->id}/tracking", [
            'shipping_carrier' => 'DHL Express',
            'tracking_number' => 'DHL123456',
        ])->assertStatus(422);
        $this->assertEquals('pending', $unpaidOrder->fresh()->status);

        // Healthy paid confirmed order: tracking IS allowed -> shipped, but retry refund MUST return 422 (Item 5)
        $paidOrder = Order::create([
            'user_id' => $user->id,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'razorpay',
            'razorpay_order_id' => 'order_rzp_paid_5',
            'razorpay_payment_id' => 'pay_healthy_5',
            'subtotal' => 120.0,
            'total' => 120.0,
            'shipping_name' => 'Healthy Buyer',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '101 Ink St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'confirmed_at' => now(),
        ]);

        $this->postJson("/api/admin/orders/{$paidOrder->id}/refund-retry")->assertStatus(422);
        $this->assertEquals('paid', $paidOrder->fresh()->payment_status);
        $this->assertEquals('confirmed', $paidOrder->fresh()->status);

        $this->putJson("/api/admin/orders/{$paidOrder->id}/tracking", [
            'shipping_carrier' => 'DHL Express',
            'tracking_number' => 'DHL777888',
        ])->assertStatus(200)
            ->assertJsonPath('order.status', 'shipped');
    }

    public function test_item6_admin_lockout_is_scoped_by_email_and_ip_and_mfa_enforces_totp(): void
    {
        config(['sanctum.stateful' => ['localhost', 'localhost:3000', '127.0.0.1']]);

        $admin = $this->makeAdmin('mfa-admin@protokeylab.com');

        // 5 wrong passwords from attacker IP locks ONLY (email + attacker IP)
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
                ->postJson('/api/admin/auth/login', [
                    'email' => $admin->email,
                    'password' => 'WrongPass123!',
                ])->assertStatus(401);
        }

        // Attacker IP gets 429 on 6th attempt
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => 'VeryStrongAdminPass#2026!',
            ])->assertStatus(429);

        // Real admin from different IP logs in cleanly (200)
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.88'])
            ->withHeaders(['Origin' => 'http://localhost:3000'])
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => 'VeryStrongAdminPass#2026!',
            ])->assertStatus(200)
            ->assertJsonPath('admin.email', $admin->email);

        // Enroll TOTP MFA as signed-in admin (requires current_password)
        $setupRes = $this->postJson('/api/admin/auth/mfa/setup', [
            'current_password' => 'VeryStrongAdminPass#2026!',
        ])->assertStatus(200);
        $secret = $setupRes->json('secret');
        $this->assertNotEmpty($secret);

        $totp = app(TotpService::class);
        $validCode = $totp->generateCode($secret);

        $enableRes = $this->postJson('/api/admin/auth/mfa/enable', [
            'current_password' => 'VeryStrongAdminPass#2026!',
            'code' => $validCode,
        ])
            ->assertStatus(200)
            ->assertJsonPath('admin.mfa_enabled', true);
        $recoveryCodes = $enableRes->json('recovery_codes');
        $this->assertCount(8, $recoveryCodes);

        // Sign out and attempt login: must return mfa_required and NOT authorize /api/admin/auth/me
        $this->postJson('/api/admin/auth/logout')->assertStatus(200);

        $challengeRes = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.88'])
            ->withHeaders(['Origin' => 'http://localhost:3000'])
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => 'VeryStrongAdminPass#2026!',
            ])->assertStatus(200)
            ->assertJsonPath('mfa_required', true);

        $mfaToken = $challengeRes->json('mfa_token');
        $this->assertNotEmpty($mfaToken);

        $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->getJson('/api/admin/auth/me')
            ->assertStatus(401);

        // Wrong MFA code rejected
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.88'])
            ->withHeaders(['Origin' => 'http://localhost:3000'])
            ->postJson('/api/admin/auth/mfa/verify', [
                'mfa_token' => $mfaToken,
                'code' => '000000',
            ])->assertStatus(401);

        // Single-use recovery code succeeds and grants admin session
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.88'])
            ->withHeaders(['Origin' => 'http://localhost:3000'])
            ->postJson('/api/admin/auth/mfa/verify', [
                'mfa_token' => $mfaToken,
                'code' => $recoveryCodes[0],
            ])->assertStatus(200)
            ->assertJsonPath('admin.email', $admin->email);

        $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->getJson('/api/admin/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('admin.email', $admin->email);
    }

    public function test_item12_and_item13_custom_order_migration_and_safe_user_verification_command(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        Storage::disk('public')->put('custom-orders/legacy-sample.jpg', 'fake-image-bytes');
        $cor = CustomOrderRequest::create([
            'name' => 'Legacy Client',
            'email' => 'legacyclient@example.com',
            'phone' => '+919876543210',
            'character_name' => 'Spike Spiegel',
            'size_preference' => 'standard',
            'reference_images' => ['http://localhost/storage/custom-orders/legacy-sample.jpg'],
            'status' => 'new',
        ]);

        Artisan::call('app:migrate-custom-order-attachments');

        $this->assertFalse(Storage::disk('public')->exists('custom-orders/legacy-sample.jpg'));
        $this->assertTrue(Storage::disk('local')->exists('custom-orders/legacy-sample.jpg'));
        $this->assertEquals(['custom-orders/legacy-sample.jpg'], $cor->fresh()->reference_images);

        $admin = $this->makeAdmin('attach@protokeylab.com');
        Sanctum::actingAs($admin);
        $this->get("/api/admin/custom-orders/{$cor->id}/attachments/0")->assertStatus(200);

        // Item 13: Unconditional verify-existing-users refuses to run
        $unverified = User::create([
            'name' => 'Old Unverified',
            'email' => 'oldunverified@example.com',
            'password' => Hash::make('KnownStrangerPass#2026'),
            'email_verified_at' => null,
        ]);

        $this->assertEquals(1, Artisan::call('app:verify-existing-users'));
        $this->assertNull($unverified->fresh()->email_verified_at);

        // With --before and --force-password-reset -> verifies & invalidates password + bumps auth_version
        $this->assertEquals(0, Artisan::call('app:verify-existing-users', [
            '--before' => now()->addMinute()->toIso8601String(),
            '--force-password-reset' => true,
        ]));

        $refreshed = $unverified->fresh();
        $this->assertNotNull($refreshed->email_verified_at);
        $this->assertEquals(2, $refreshed->auth_version);
        $this->assertFalse(Hash::check('KnownStrangerPass#2026', $refreshed->password));
    }
}
