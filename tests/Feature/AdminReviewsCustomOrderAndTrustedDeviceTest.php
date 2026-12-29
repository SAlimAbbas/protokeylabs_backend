<?php

namespace Tests\Feature;

use App\Mail\CustomOrderUpdatedMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\AdminUser;
use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\CloudinaryService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminReviewsCustomOrderAndTrustedDeviceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_custom_order_accepts_scale_radio_values_and_life_size_without_budget(): void
    {
        $mockCaptcha = $this->createMock(CaptchaService::class);
        $mockCaptcha->method('verifyOrFail');
        $this->app->instance(CaptchaService::class, $mockCaptcha);

        foreach (['1/8', '1/6', '1/4', 'life_size'] as $idx => $size) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => "10.0.0." . ($idx + 10)])->postJson('/api/custom-orders', [
                'name' => "Collector {$idx}",
                'email' => "collector{$idx}@example.com",
                'character_name' => 'Guts Berserker',
                'size_preference' => $size,
                'captcha_id' => 'skip',
                'captcha_code' => 'SKIP1',
            ])->assertOk();

            $ref = $res->json('reference_number');
            $row = CustomOrderRequest::where('reference_number', $ref)->firstOrFail();
            $this->assertSame($size, $row->size_preference);
            $this->assertNull($row->budget_range);
        }
    }

    public function test_admin_can_create_multiple_custom_reviews_with_image_proof(): void
    {
        $admin = AdminUser::create([
            'name' => 'Studio Admin',
            'email' => 'reviews-admin@protokeylab.com',
            'password' => Hash::make('StrongAdminPass#2026!'),
            'is_super_admin' => true,
        ]);

        $mockCld = $this->createMock(CloudinaryService::class);
        $mockCld->method('isConfigured')->willReturn(false);
        $mockCld->method('storePrivateImageStripExif')->willReturnCallback(function ($file) {
            return $file->store('reviews', 'local');
        });
        $mockCld->method('applyWatermarkToUrl')->willReturnArgument(0);
        $this->app->instance(CloudinaryService::class, $mockCld);

        $product = Product::create([
            'name' => 'Zoro King of Hell',
            'price' => 150.00,
            'price_inr' => 13500.00,
            'short_description' => '1/6 resin statue.',
            'description' => '<p>Santoryu display piece.</p>',
            'stock_qty' => 5,
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $proof1 = UploadedFile::fake()->image('proof1.png', 400, 400);
        $r1 = $this->post('/api/admin/reviews', [
            'product_id' => $product->id,
            'author_name' => 'Rohan Kapoor',
            'rating' => 5,
            'title' => 'Crisp sword sculpt',
            'body' => 'Paint shading on the blades and smoke effect is awesome.',
            'is_approved' => '1',
            'is_verified' => '1',
            'image' => $proof1,
        ])->assertStatus(201);

        $review1Id = (int) $r1->json('review.id');
        $this->assertSame('Rohan Kapoor', $r1->json('review.author_name'));
        $this->assertTrue((bool) $r1->json('review.is_approved'));
        $this->assertTrue((bool) $r1->json('review.is_verified'));
        $this->assertSame("/api/reviews/{$review1Id}/image", $r1->json('review.image_url'));

        // Adding a second manual review on the same product must succeed (user_id is null)
        $this->post('/api/admin/reviews', [
            'product_id' => $product->id,
            'author_name' => 'Meera Nair',
            'rating' => 4,
            'body' => 'Packed securely in dense custom foam.',
            'is_approved' => '1',
            'is_verified' => '1',
        ])->assertStatus(201);

        $this->assertSame(2, Review::where('product_id', $product->id)->count());

        $public = $this->getJson("/api/products/{$product->slug}")->assertOk();
        $reviews = $public->json('product.reviews');
        $this->assertCount(2, $reviews);
        $names = array_map(fn ($r) => $r['user']['name'], $reviews);
        $this->assertContains('Rohan Kapoor', $names);
        $this->assertContains('Meera Nair', $names);

        // Public proof image endpoint serves approved admin-created review proof image
        $this->get("/api/reviews/{$review1Id}/image")->assertOk();
    }

    public function test_admin_trusted_device_cookie_remembers_mfa_and_respects_ua_and_auth_version(): void
    {
        $totp = app(TotpService::class);
        $secret = $totp->generateSecret();
        $password = 'VeryStrongAdminPass#2026!';

        $admin = AdminUser::create([
            'name' => 'MFA Admin',
            'email' => 'mfa-device@protokeylab.com',
            'password' => Hash::make($password),
            'is_super_admin' => true,
            'mfa_enabled' => true,
            'mfa_secret' => $secret,
        ]);

        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0';
        $spaHeaders = [
            'User-Agent' => $ua,
            'Referer' => 'http://localhost/admin/login',
            'Origin' => 'http://localhost',
        ];

        // 1. First login requires MFA challenge
        $step1 = $this->withHeaders($spaHeaders)->postJson('/api/admin/auth/login', [
            'email' => $admin->email,
            'password' => $password,
            'remember_device' => true,
        ])->assertOk();

        $this->assertTrue((bool) $step1->json('mfa_required'));
        $mfaToken = (string) $step1->json('mfa_token');

        // 2. Verify MFA with remember_device=true -> sets pkl_admin_trusted_device + remember token
        $code = $totp->generateCode($secret);
        $step2 = $this->withHeaders($spaHeaders)->postJson('/api/admin/auth/mfa/verify', [
            'mfa_token' => $mfaToken,
            'code' => $code,
            'remember_device' => true,
        ])->assertOk();

        $step2->assertCookie('pkl_admin_trusted_device');
        $rawCookieObj = collect($step2->headers->getCookies())
            ->first(fn ($c) => $c->getName() === 'pkl_admin_trusted_device');
        $this->assertNotNull($rawCookieObj);
        $trustedCookie = $rawCookieObj->getValue();
        $this->assertNotEmpty($trustedCookie);
        $this->assertNotNull($admin->fresh()->remember_token);

        // 3. Re-login on SAME device/UA skips MFA cleanly
        $trustedLogin = $this->withCredentials()
            ->withHeaders($spaHeaders)
            ->withUnencryptedCookie('pkl_admin_trusted_device', (string) $trustedCookie)
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => $password,
            ])->assertOk();

        $this->assertFalse((bool) $trustedLogin->json('mfa_required'));

        // 4. Re-login with DIFFERENT User-Agent MUST still require MFA
        $otherDevice = $this->withCredentials()
            ->withHeaders([
                'User-Agent' => 'DifferentBrowser/1.0',
                'Referer' => 'http://localhost/admin/login',
                'Origin' => 'http://localhost',
            ])
            ->withUnencryptedCookie('pkl_admin_trusted_device', (string) $trustedCookie)
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => $password,
            ])->assertOk();
        $this->assertTrue((bool) $otherDevice->json('mfa_required'));

        // 5. Incrementing auth_version invalidates previously trusted devices
        $admin->forceFill(['auth_version' => 2])->save();
        $afterRotation = $this->withCredentials()
            ->withHeaders($spaHeaders)
            ->withUnencryptedCookie('pkl_admin_trusted_device', (string) $trustedCookie)
            ->postJson('/api/admin/auth/login', [
                'email' => $admin->email,
                'password' => $password,
            ])->assertOk();
        $this->assertTrue((bool) $afterRotation->json('mfa_required'));
    }

    public function test_custom_order_and_order_lifecycle_updates_queue_customer_emails(): void
    {
        Mail::fake();

        $mockCaptcha = $this->createMock(CaptchaService::class);
        $mockCaptcha->method('verifyOrFail');
        $this->app->instance(CaptchaService::class, $mockCaptcha);

        $subRes = $this->postJson('/api/custom-orders', [
            'name' => 'Dev Collector',
            'email' => 'client-custom@example.com',
            'character_name' => 'Gojo Satoru',
            'size_preference' => 'life_size',
            'captcha_id' => 'skip',
            'captcha_code' => 'SKIP1',
        ])->assertOk();

        $ref = (string) $subRes->json('reference_number');
        $cor = CustomOrderRequest::where('reference_number', $ref)->firstOrFail();

        Mail::assertQueued(CustomOrderUpdatedMail::class, function (CustomOrderUpdatedMail $mail) {
            return $mail->hasTo('client-custom@example.com') && $mail->isSubmissionAck === true;
        });

        $admin = AdminUser::create([
            'name' => 'Mail Admin',
            'email' => 'mail-admin@protokeylab.com',
            'password' => Hash::make('VeryStrongPass#2026!'),
            'is_super_admin' => true,
        ]);
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $updateRes = $this->putJson("/api/admin/custom-orders/{$cor->id}", [
            'status' => 'quoted',
            'quoted_price_inr' => 5500.00,
            'admin_notes' => '1:1 life-size sculpt quote includes reinforced crate.',
        ])->assertOk()
            ->assertJsonPath('customOrder.quoted_price_inr', '5500.00');

        $cor->refresh();
        $this->assertNotNull($cor->quoted_price);
        $this->assertGreaterThan(0, (float) $cor->quoted_price);
        $this->assertEqualsWithDelta(5500.00, (float) $cor->quoted_price_inr, 0.01);

        Mail::assertQueued(CustomOrderUpdatedMail::class, function (CustomOrderUpdatedMail $mail) {
            if (!$mail->hasTo('client-custom@example.com') || $mail->isSubmissionAck) {
                return false;
            }
            $html = $mail->render();
            return str_contains($html, '₹5,500.00 INR')
                && str_contains($html, 'approx. $')
                && str_contains($html, 'Quoted')
                && str_contains($html, 'reinforced crate');
        });

        $order = Order::create([
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'payment_method' => 'razorpay',
            'subtotal' => 100.00,
            'shipping_charge' => 10.00,
            'total' => 110.00,
            'guest_email' => 'order-client@example.com',
            'shipping_name' => 'Order Buyer',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '22 Studio Lane',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);

        $this->putJson("/api/admin/orders/{$order->id}/status", [
            'status' => 'processing',
            'note' => 'Airbrushing started in studio.',
        ])->assertOk();

        Mail::assertQueued(OrderStatusUpdatedMail::class, function (OrderStatusUpdatedMail $mail) {
            if (!$mail->hasTo('order-client@example.com')) {
                return false;
            }
            $html = $mail->render();
            return str_contains($html, 'Processing')
                && str_contains($html, 'Airbrushing started in studio.');
        });

        $this->putJson("/api/admin/orders/{$order->id}/tracking", [
            'shipping_carrier' => 'DTDC Express',
            'tracking_number' => 'DTDC99887766',
            'tracking_url' => 'https://track.dtdc.example/DTDC99887766',
        ])->assertOk();

        Mail::assertQueued(OrderStatusUpdatedMail::class, function (OrderStatusUpdatedMail $mail) {
            if (!$mail->hasTo('order-client@example.com') || !$mail->trackingUpdated) {
                return false;
            }
            $html = $mail->render();
            return str_contains($html, 'DTDC Express')
                && str_contains($html, 'DTDC99887766')
                && str_contains($html, 'https://track.dtdc.example/DTDC99887766');
        });
    }

    public function test_wishlist_endpoint_succeeds_and_order_emails_use_order_sender_and_gmail_reply_to(): void
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $product = Product::create([
            'name' => 'Wishlist Test Figure',
            'price' => 120.00,
            'price_inr' => 10000.00,
            'short_description' => '1/6 statue.',
            'description' => '<p>Test item.</p>',
            'stock_qty' => 3,
            'is_active' => true,
        ]);

        Sanctum::actingAs($user, ['*'], 'sanctum');

        $this->postJson('/api/account/wishlist/toggle', ['product_id' => $product->id])
            ->assertOk()
            ->assertJsonPath('added', true);

        $this->getJson('/api/account/wishlist')
            ->assertOk()
            ->assertJsonPath('ids.0', $product->id)
            ->assertJsonPath('products.0.id', $product->id);

        $this->assertIsArray(config('mail.mailers.orders_smtp'));

        $order = Order::create([
            'order_number' => 'PKL-MAIL-2026',
            'guest_email' => 'collector@example.com',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'status' => 'confirmed',
            'subtotal' => 100.00,
            'shipping_charge' => 0.00,
            'cod_charge' => 0.00,
            'discount_amount' => 0.00,
            'total' => 100.00,
            'shipping_name' => 'Collector',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '12 Studio Lane',
            'shipping_city' => 'Kanpur',
            'shipping_state' => 'UP',
            'shipping_pincode' => '208001',
            'shipping_country' => 'IN',
            'shipping_method' => 'standard',
        ]);

        $confEnv = (new OrderConfirmationMail($order))->envelope();
        $this->assertSame('order@protokeylabs.com', $confEnv->from?->address);
        $this->assertSame('protokeylabs@gmail.com', $confEnv->replyTo[0]->address ?? null);

        $statusEnv = (new OrderStatusUpdatedMail($order))->envelope();
        $this->assertSame('order@protokeylabs.com', $statusEnv->from?->address);
        $this->assertSame('protokeylabs@gmail.com', $statusEnv->replyTo[0]->address ?? null);

        $cor = CustomOrderRequest::create([
            'name' => 'Collector',
            'email' => 'collector@example.com',
            'phone' => '9876543210',
            'character_name' => 'Jett',
            'series_reference' => 'Valorant',
            'size_preference' => '1/6',
            'status' => 'new',
        ]);
        $customEnv = (new CustomOrderUpdatedMail($cor, false))->envelope();
        $this->assertSame('protokeylabs@gmail.com', $customEnv->replyTo[0]->address ?? null);
    }
}
