<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmationMail;
use App\Models\AdminUser;
use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Models\User;
use App\Services\RazorpayPaymentService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase1ReviewFixesRound3Test extends TestCase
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

    protected function makeAdmin(string $email = 'admin3@protokeylab.com'): AdminUser
    {
        return AdminUser::create([
            'name' => 'Admin Round 3',
            'email' => $email,
            'password' => Hash::make('VeryStrongAdminPass#2026!'),
            'is_super_admin' => true,
        ]);
    }

    protected function makeVariantProduct(float $price = 140.0, int $stock = 5): array
    {
        $product = Product::create([
            'name' => 'Round 3 Statue',
            'slug' => 'round-3-statue-' . uniqid(),
            'short_description' => 'Limited sculpt',
            'description' => 'Hand-painted anime statue',
            'price' => $price,
            'sku' => 'PKL-R3-' . uniqid(),
            'stock_qty' => $stock,
            'is_active' => true,
        ]);

        $variation = ProductVariation::create([
            'product_id' => $product->id,
            'scale' => '1/6',
            'scale_label' => '1/6 Collector Scale',
            'height_cm' => 30.0,
            'price' => $price,
            'sku' => 'PKL-R3-16-' . uniqid(),
            'stock_qty' => $stock,
            'is_default' => true,
        ]);

        return [$product, $variation];
    }

    public function test_item1_and_item3_guest_signed_order_data_and_order_confirmation_mail_queued(): void
    {
        Mail::fake();

        $mock = $this->createMock(RazorpayPaymentService::class);
        $mock->method('isOnlineEnabled')->willReturn(true);
        $mock->method('getKeyId')->willReturn('rzp_test_key');
        $mock->method('getCurrency')->willReturn('INR');
        $mock->method('createRazorpayOrder')->willReturn('order_rzp_mail_1');
        $mock->method('verifyPaymentSignature')->willReturn(true);
        $mock->method('fetchPayment')->willReturn([
            'id' => 'pay_mail_1',
            'order_id' => 'order_rzp_mail_1',
            'amount' => 14000,
            'currency' => 'INR',
            'status' => 'captured',
            'captured' => true,
        ]);
        $this->app->instance(RazorpayPaymentService::class, $mock);
        \App\Models\CurrencyRate::updateOrCreate(['code' => 'INR'], ['rate' => 1.0, 'fetched_at' => now()]);

        [$product, $variation] = $this->makeVariantProduct(140.0, 5);

        // COD guest checkout queues OrderConfirmationMail & returns signed guest_order_url usable by frontend /orders/guest/:number
        $codRes = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Guest Receiver',
            'shipping_email' => 'guest-mail@example.com',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '100 Ink Way',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(200);

        $codOrderNum = $codRes->json('order_number');
        $guestUrl = $codRes->json('guest_order_url');
        $this->assertNotEmpty($guestUrl);

        Mail::assertQueued(OrderConfirmationMail::class, function (OrderConfirmationMail $mail) use ($codOrderNum) {
            return $mail->hasTo('guest-mail@example.com') && $mail->order->order_number === $codOrderNum;
        });

        // Frontend extracts query params & loads signed order JSON
        $parsedQuery = parse_url($guestUrl, PHP_URL_QUERY);
        $this->getJson("/api/orders/guest/{$codOrderNum}?{$parsedQuery}")
            ->assertStatus(200)
            ->assertJsonPath('order.order_number', $codOrderNum)
            ->assertJsonPath('order.shipping_name', 'Guest Receiver');

        // Unsigned guest request is rejected
        $this->getJson("/api/orders/guest/{$codOrderNum}")->assertStatus(403);

        // Pending Razorpay order does NOT send confirmation mail until captured
        Mail::fake();
        $rzpRes = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Online Receiver',
            'shipping_email' => 'online-mail@example.com',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '100 Ink Way',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
            'payment_method' => 'razorpay',
        ])->assertStatus(200);

        Mail::assertNothingQueued();

        $rzpOrderNum = $rzpRes->json('order_number');
        $this->postJson('/api/payment/verify', [
            'order_number' => $rzpOrderNum,
            'razorpay_order_id' => 'order_rzp_mail_1',
            'razorpay_payment_id' => 'pay_mail_1',
            'razorpay_signature' => 'valid_sig',
        ])->assertStatus(200);

        Mail::assertQueued(OrderConfirmationMail::class, function (OrderConfirmationMail $mail) use ($rzpOrderNum) {
            return $mail->hasTo('online-mail@example.com') && $mail->order->order_number === $rzpOrderNum;
        });
    }

    public function test_item2_and_item5_mfa_setup_replacement_requires_credentials_and_per_account_mfa_rate_limit(): void
    {
        $admin = $this->makeAdmin('mfa-r3@protokeylab.com');
        Sanctum::actingAs($admin);

        // Item 2: Setup without current_password rejected (422)
        $this->postJson('/api/admin/auth/mfa/setup', [])->assertStatus(422);
        // Setup with wrong current_password rejected (422)
        $this->postJson('/api/admin/auth/mfa/setup', [
            'current_password' => 'WrongPassword123!',
        ])->assertStatus(422);

        // Valid current_password authorizes initial setup
        $setup1 = $this->postJson('/api/admin/auth/mfa/setup', [
            'current_password' => 'VeryStrongAdminPass#2026!',
        ])->assertStatus(200);
        $secret1 = $setup1->json('secret');

        $totp = app(TotpService::class);
        $code1 = $totp->generateCode($secret1);

        // Enable without current_password rejected (422)
        $this->postJson('/api/admin/auth/mfa/enable', ['code' => $code1])->assertStatus(422);

        // Enable with current_password succeeds
        $enable1 = $this->postJson('/api/admin/auth/mfa/enable', [
            'current_password' => 'VeryStrongAdminPass#2026!',
            'code' => $code1,
        ])->assertStatus(200);
        $recoveryCodes = $enable1->json('recovery_codes');

        // Replacement when MFA is ALREADY enabled: must reject without current_code!
        $this->postJson('/api/admin/auth/mfa/setup', [
            'current_password' => 'VeryStrongAdminPass#2026!',
        ])->assertStatus(422);

        // Replacement with wrong current_code rejected (422)
        $this->postJson('/api/admin/auth/mfa/setup', [
            'current_password' => 'VeryStrongAdminPass#2026!',
            'current_code' => '000000',
        ])->assertStatus(422);

        // Replacement with valid recovery code succeeds!
        $this->postJson('/api/admin/auth/mfa/setup', [
            'current_password' => 'VeryStrongAdminPass#2026!',
            'current_code' => $recoveryCodes[0],
        ])->assertStatus(200);

        // Item 5: Per-account failed MFA limit (5 failures locks account MFA verification across challenges/IPs -> 429)
        $admin2 = $this->makeAdmin('mfa-lockout@protokeylab.com');
        $secret2 = $totp->generateSecret();
        $admin2->forceFill([
            'mfa_enabled' => true,
            'mfa_secret' => $secret2,
            'mfa_recovery_codes' => [Hash::make('RECOVER123')],
        ])->save();

        for ($i = 0; $i < 5; $i++) {
            $challenge = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.' . (20 + $i)])
                ->postJson('/api/admin/auth/login', [
                    'email' => $admin2->email,
                    'password' => 'VeryStrongAdminPass#2026!',
                ])->assertStatus(200)
                ->assertJsonPath('mfa_required', true);

            $mfaToken = $challenge->json('mfa_token');
            $res = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.' . (20 + $i)])
                ->postJson('/api/admin/auth/mfa/verify', [
                    'mfa_token' => $mfaToken,
                    'code' => '000000',
                ]);

            $this->assertEquals($i < 4 ? 401 : 429, $res->status());
        }

        // Subsequent attempt even from a new IP with a valid code gets 429 while account MFA is locked
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->postJson('/api/admin/auth/login', [
                'email' => $admin2->email,
                'password' => 'VeryStrongAdminPass#2026!',
                'code' => $totp->generateCode($secret2),
            ])->assertStatus(429);
    }

    public function test_item6_attachment_migration_verifies_private_copy_before_deleting_public_file(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $bytes = 'authentic-attachment-binary-payload';
        Storage::disk('public')->put('custom-orders/verify-ok.png', $bytes);

        // Simulate corrupted/mismatched pre-existing private file that shouldn't cause public file deletion!
        Storage::disk('public')->put('custom-orders/verify-mismatch.png', $bytes);
        Storage::disk('local')->put('custom-orders/verify-mismatch.png', 'corrupted-partial-bytes');

        $corOk = CustomOrderRequest::create([
            'name' => 'Safe Copy Client',
            'email' => 'safecopy@example.com',
            'phone' => '+919876543210',
            'character_name' => 'Eren Yeager',
            'size_preference' => 'standard',
            'reference_images' => ['http://localhost/storage/custom-orders/verify-ok.png'],
            'status' => 'new',
        ]);

        $corMismatch = CustomOrderRequest::create([
            'name' => 'Mismatch Client',
            'email' => 'mismatch@example.com',
            'phone' => '+919876543210',
            'character_name' => 'Levi Ackerman',
            'size_preference' => 'standard',
            'reference_images' => ['http://localhost/storage/custom-orders/verify-mismatch.png'],
            'status' => 'new',
        ]);

        Artisan::call('app:migrate-custom-order-attachments');

        // Verified copy: moved safely and public deleted
        $this->assertFalse(Storage::disk('public')->exists('custom-orders/verify-ok.png'));
        $this->assertTrue(Storage::disk('local')->exists('custom-orders/verify-ok.png'));
        $this->assertEquals($bytes, Storage::disk('local')->get('custom-orders/verify-ok.png'));
        $this->assertEquals(['custom-orders/verify-ok.png'], $corOk->fresh()->reference_images);

        // Mismatched private copy: public file MUST NOT be deleted and row remains untouched
        $this->assertTrue(Storage::disk('public')->exists('custom-orders/verify-mismatch.png'));
        $this->assertEquals(
            ['http://localhost/storage/custom-orders/verify-mismatch.png'],
            $corMismatch->fresh()->reference_images
        );
    }
}
