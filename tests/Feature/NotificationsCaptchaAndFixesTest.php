<?php

namespace Tests\Feature;

use App\Models\AdminNotification;
use App\Models\AdminUser;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Review;
use App\Models\Series;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\CaptchaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationsCaptchaAndFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $zone = ShippingZone::create([
            'name' => 'India Domestic',
            'standard_rate_usd' => 5.0,
            'express_rate_usd' => 12.0,
            'free_shipping_threshold_usd' => 100.0,
            'estimated_days_min' => 3,
            'estimated_days_max' => 6,
            'cod_allowed' => true,
            'is_active' => true,
        ]);
        ShippingZoneCountry::create([
            'zone_id' => $zone->id,
            'country_iso2' => 'IN',
            'country_name' => 'India',
        ]);
    }

    public function test_captcha_challenge_renders_png_and_enforces_single_use_and_attempt_cap(): void
    {
        config()->set('services.captcha.required', true);

        $res = $this->getJson('/api/captcha/challenge')
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie');

        $captchaId = $res->json('captcha_id');
        $imgUrl = $res->json('image_data_url');
        $this->assertNotEmpty($captchaId);
        $this->assertStringStartsWith('data:image/png;base64,', (string) $imgUrl);
        $decoded = base64_decode(substr((string) $imgUrl, strlen('data:image/png;base64,')));
        $this->assertStringStartsWith("\x89PNG", $decoded);

        // Wrong answer rejected on contact form
        $this->postJson('/api/contact', [
            'name' => 'Test User',
            'email' => 'spam@example.com',
            'subject' => 'Question',
            'message' => 'Hello there, checking contact form validation.',
            'captcha_id' => $captchaId,
            'captcha_code' => 'WRONG',
        ])->assertStatus(422)->assertJsonValidationErrors('captcha_code');

        // Also enforce on Register, Login, Forgot Password, Custom Order, Guest Checkout
        $this->postJson('/api/auth/register', [
            'name' => 'Tester',
            'email' => 'reg-cap@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'captcha_id' => $captchaId,
            'captcha_code' => 'WRONG',
        ])->assertStatus(422)->assertJsonValidationErrors('captcha_code');

        $this->postJson('/api/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'Password123!',
            'captcha_id' => $captchaId,
            'captcha_code' => 'WRONG',
        ])->assertStatus(422)->assertJsonValidationErrors('captcha_code');

        // 4th and 5th wrong attempts burn the challenge
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/auth/forgot-password', [
                'email' => 'nobody@example.com',
                'captcha_id' => $captchaId,
                'captcha_code' => 'WRONG',
            ])->assertStatus(422)->assertJsonValidationErrors('captcha_code');
        }
        $this->assertNull(Cache::get("captcha:challenge:{$captchaId}"));

        // Verify valid single-use acceptance + replay prevention
        $service = app(CaptchaService::class);
        $validId = (string) Str::uuid();
        Cache::put("captcha:challenge:{$validId}", [
            'digest' => hash_hmac('sha256', 'K7M4P', (string) config('app.key')),
            'attempts' => 0,
        ], now()->addMinutes(5));

        Mail::fake();
        $this->postJson('/api/contact', [
            'name' => 'Aarav',
            'email' => 'aarav@example.com',
            'subject' => 'Custom request follow-up',
            'message' => 'Checking lead time for 1/4 resin figures.',
            'captcha_id' => $validId,
            'captcha_code' => 'k7m4p',
        ])->assertOk();

        // Replay of same captcha_id rejected
        $this->postJson('/api/contact', [
            'name' => 'Aarav',
            'email' => 'aarav@example.com',
            'subject' => 'Replay test',
            'message' => 'Replay attempt with consumed captcha challenge.',
            'captcha_id' => $validId,
            'captcha_code' => 'K7M4P',
        ])->assertStatus(422)->assertJsonValidationErrors('captcha_code');
    }

    public function test_admin_and_customer_notifications_end_to_end_and_contact_messages_admin_crud(): void
    {
        Mail::fake();

        $admin = AdminUser::create([
            'name' => 'Admin Chief',
            'email' => 'notif-admin@protokeylabs.test',
            'password' => Hash::make('AdminPass#123'),
            'role' => 'super_admin',
        ]);

        $series = Series::create(['name' => 'Test Series', 'slug' => 'test-series', 'is_active' => true]);
        $product = Product::create([
            'series_id' => $series->id,
            'name' => 'Golden Blaster Prop',
            'slug' => 'golden-blaster-prop',
            'sku' => 'GBP-01',
            'price' => 99.00,
            'stock_qty' => 2,
            'short_description' => 'Custom resin blaster',
            'description' => '<p>Detailed sculpt.</p>',
            'is_active' => true,
        ]);
        $variation = ProductVariation::create([
            'product_id' => $product->id,
            'scale' => '1/1',
            'scale_label' => '1/1 Full Scale',
            'height_cm' => 30,
            'price' => 99.00,
            'sku' => 'GBP-01-11',
            'stock_qty' => 2,
            'is_default' => true,
        ]);

        // 1. Customer registers -> admin gets new_customer, customer gets welcome
        $regRes = $this->postJson('/api/auth/register', [
            'name' => 'Kenji Collector',
            'email' => 'kenji-notif@example.com',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
        ])->assertOk();

        $customer = User::where('email', 'kenji-notif@example.com')->firstOrFail();
        $customer->forceFill(['email_verified_at' => now()])->save();

        // 2. Guest submits contact -> admin gets new_contact and admin can read + delete it
        $this->postJson('/api/contact', [
            'name' => 'Maya',
            'email' => 'maya@example.com',
            'subject' => 'Shipping question',
            'message' => 'Do you ship collectibles with foam inserts?',
        ])->assertOk();

        // 3. Customer submits custom commission -> admin gets new_commission
        $this->postJson('/api/custom-orders', [
            'name' => 'Kenji Collector',
            'email' => 'kenji-notif@example.com',
            'character_name' => 'Cloud Strife',
            'size_preference' => 'large',
        ])->assertOk();

        // 4. Customer buys 2 qty -> stock hits 0 -> admin gets new_order AND out_of_stock; customer gets order_placed
        Sanctum::actingAs($customer, ['customer'], 'sanctum');
        $orderRes = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 2]],
            'shipping_name' => 'Kenji Collector',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '14 MG Road',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'Maharashtra',
            'shipping_pincode' => '400001',
            'shipping_country' => 'IN',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertOk();

        $orderNumber = $orderRes->json('order_number');
        $orderId = $orderRes->json('order.id');

        // Verify notifications created in DB
        $this->assertTrue(AdminNotification::where('type', 'new_customer')->exists());
        $this->assertTrue(AdminNotification::where('type', 'new_contact')->exists());
        $this->assertTrue(AdminNotification::where('type', 'new_commission')->exists());
        $this->assertTrue(AdminNotification::where('type', 'new_order')->exists());
        $this->assertTrue(AdminNotification::where('type', 'out_of_stock')->exists());

        // Customer cannot access admin notifications
        $this->getJson('/api/admin/notifications')->assertStatus(403);

        // Other customer cannot read/mark Kenji's notification
        $otherUser = User::create([
            'name' => 'Other User',
            'email' => 'other-notif@example.com',
            'password' => Hash::make('StrongPass123!'),
            'is_active' => true,
        ]);
        $kenjiNotif = UserNotification::where('user_id', $customer->id)->latest()->firstOrFail();

        $this->actingAs($otherUser, 'web');
        $this->postJson("/api/account/notifications/{$kenjiNotif->id}/read")->assertStatus(404);

        // Admin transitions status -> Kenji receives order_status_updated notification
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');
        $this->putJson("/api/admin/orders/{$orderId}/status", [
            'status' => 'shipped',
            'note' => 'Dispatched via DHL',
        ])->assertOk();

        // Admin views contact messages, marks read, and marks all notifications read
        $contactList = $this->getJson('/api/admin/contact-messages')->assertOk();
        $contactId = $contactList->json('messages.0.id');
        $this->patchJson("/api/admin/contact-messages/{$contactId}/read")->assertOk();
        $this->assertNotNull(ContactMessage::find($contactId)?->read_at);
        $this->deleteJson("/api/admin/contact-messages/{$contactId}")->assertOk();

        $adminNotifRes = $this->getJson('/api/admin/notifications')->assertOk();
        $this->assertGreaterThanOrEqual(5, $adminNotifRes->json('unread_count'));
        $firstAdminNotifId = $adminNotifRes->json('notifications.0.id');
        $this->postJson("/api/admin/notifications/{$firstAdminNotifId}/read")->assertOk();
        $this->postJson('/api/admin/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 0);

        // Kenji checks customer notifications & marks all read
        $this->actingAs($customer, 'web');
        $userNotifRes = $this->getJson('/api/account/notifications')->assertOk();
        $types = collect($userNotifRes->json('notifications'))->pluck('type')->all();
        $this->assertContains('account_welcome', $types);
        $this->assertContains('order_placed', $types);
        $this->assertContains('order_status_updated', $types);
        $this->postJson('/api/account/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 0);
    }

    public function test_google_oauth_relative_redirect_uses_request_origin(): void
    {
        config()->set('services.google.client_id', 'test-client-id');
        config()->set('services.google.client_secret', 'test-client-secret');
        config()->set('services.google.redirect', '/api/auth/google/callback');

        $res = $this->getJson('http://localhost:3000/api/auth/google/url?redirect=/account/orders')
            ->assertOk()
            ->assertJsonPath('configured', true);

        $this->assertStringContainsString(
            urlencode('http://localhost:3000/api/auth/google/callback'),
            (string) $res->json('url')
        );
    }
}
