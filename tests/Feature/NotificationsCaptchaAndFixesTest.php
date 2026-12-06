<?php

namespace Tests\Feature;

use App\Models\AdminNotification;
use App\Models\AdminUser;
use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\OrderItem;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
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

    public function test_reviews_require_delivered_order_and_support_single_image_upload(): void
    {
        Storage::fake('local');

        $admin = AdminUser::create([
            'name' => 'Review Admin',
            'email' => 'rev-admin@protokeylabs.test',
            'password' => Hash::make('AdminPass#123'),
            'role' => 'super_admin',
        ]);
        $series = Series::create(['name' => 'Review Series', 'slug' => 'review-series', 'is_active' => true]);
        $product = Product::create([
            'series_id' => $series->id,
            'name' => 'Eren Statue',
            'slug' => 'eren-statue',
            'sku' => 'EREN-01',
            'price' => 120.00,
            'stock_qty' => 5,
            'short_description' => 'Hand-painted 1/6 resin figure.',
            'description' => '<p>Detailed sculpt.</p>',
            'is_active' => true,
        ]);

        $nonBuyer = User::create([
            'name' => 'Non Buyer',
            'email' => 'nonbuyer@example.com',
            'password' => Hash::make('Pass1234!'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        Sanctum::actingAs($nonBuyer, ['customer'], 'sanctum');
        $this->getJson("/api/products/{$product->id}/review-eligibility")
            ->assertOk()
            ->assertJsonPath('can_review', false)
            ->assertJsonPath('reason', 'purchase_required');
        $this->postJson("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'body' => 'Should be rejected.',
        ])->assertStatus(403);

        // User with shipped (not yet delivered) order is still blocked
        $buyer = User::create([
            'name' => 'Real Buyer',
            'email' => 'realbuyer@example.com',
            'password' => Hash::make('Pass1234!'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
        $order = Order::create([
            'order_number' => 'PKL-REV-ELIG-1',
            'user_id' => $buyer->id,
            'status' => 'shipped',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'subtotal' => 120.00,
            'total' => 120.00,
            'shipping_name' => 'Real Buyer',
            'shipping_phone' => '9876543210',
            'shipping_address_line1' => '100 Main St',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_method' => 'standard',
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'scale' => '1/6',
            'product_sku' => 'EREN-01',
            'product_image' => '',
            'product_series' => 'Review Series',
            'price' => 120.00,
            'qty' => 1,
            'subtotal' => 120.00,
        ]);

        $this->actingAs($buyer, 'web');
        $this->getJson("/api/products/{$product->id}/review-eligibility")
            ->assertOk()
            ->assertJsonPath('can_review', false)
            ->assertJsonPath('reason', 'awaiting_delivery');
        $this->postJson("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'body' => 'Not delivered yet.',
        ])->assertStatus(403);

        // Once delivered, buyer is eligible and can upload a single photo
        $order->forceFill(['status' => 'delivered'])->save();
        $this->getJson("/api/products/{$product->id}/review-eligibility")
            ->assertOk()
            ->assertJsonPath('can_review', true)
            ->assertJsonPath('reason', 'ok');

        // Reject multiple images (`images[]`)
        $this->post("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'body' => 'Trying two images.',
            'images' => [
                UploadedFile::fake()->image('a.jpg', 200, 200),
                UploadedFile::fake()->image('b.jpg', 200, 200),
            ],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $photo = UploadedFile::fake()->image('collector-photo.png', 300, 300);
        $res = $this->post("/api/products/{$product->id}/reviews", [
            'rating' => 5,
            'title' => 'Incredible resin finish',
            'body' => 'Paint shading looks sharp cleanly.',
            'image' => $photo,
        ], ['Accept' => 'application/json'])->assertOk();

        $reviewId = $res->json('review.id');
        $imageUrl = $res->json('review.image_url');
        $this->assertSame("/api/reviews/{$reviewId}/image", $imageUrl);
        $this->assertTrue((bool) $res->json('review.is_verified_buyer'));

        // Guest cannot view unapproved review photo yet
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        $this->get($imageUrl)->assertStatus(404);

        // Admin approves -> public product & image become visible
        Sanctum::actingAs($admin, ['admin'], 'sanctum');
        $this->patchJson("/api/admin/reviews/{$reviewId}/toggle-approved")->assertOk();

        $this->get($imageUrl)->assertOk();
        $this->getJson("/api/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('product.reviews.0.image_url', $imageUrl);
    }

    public function test_captcha_audio_wav_and_standalone_verify_proof_token(): void
    {
        config()->set('services.captcha.required', true);

        $challengeRes = $this->getJson('/api/captcha/challenge')->assertOk();
        $captchaId = (string) $challengeRes->json('captcha_id');

        $audioRes = $this->get("/api/captcha/audio/{$captchaId}")->assertOk();
        $this->assertSame('audio/wav', $audioRes->headers->get('Content-Type'));
        $wavBytes = $audioRes->getContent();
        $this->assertStringStartsWith('RIFF', (string) $wavBytes);
        $this->assertStringContainsString('WAVE', substr((string) $wavBytes, 0, 16));

        $stored = Cache::get('captcha:challenge:' . $captchaId);
        $plainCode = Crypt::decryptString($stored['encrypted_code']);

        // Wrong answer on Verify endpoint fails 422
        $this->postJson('/api/captcha/verify', [
            'captcha_id' => $captchaId,
            'captcha_code' => 'WRONG',
        ])->assertStatus(422);

        // Correct answer issues single-use proof token
        $verifyRes = $this->postJson('/api/captcha/verify', [
            'captcha_id' => $captchaId,
            'captcha_code' => strtolower($plainCode),
        ])->assertOk()->assertJsonPath('verified', true);

        $proofToken = (string) $verifyRes->json('captcha_token');
        $this->assertNotEmpty($proofToken);

        // Contact form succeeds using pre-verified proof token
        $this->postJson('/api/contact', [
            'name' => 'Asha',
            'email' => 'asha@example.com',
            'subject' => 'Order Issue',
            'message' => 'Testing verified token flow cleanly.',
            'captcha_id' => $captchaId,
            'captcha_token' => $proofToken,
        ])->assertOk();

        // Proof token is single-use: replaying it fails 422
        $this->postJson('/api/contact', [
            'name' => 'Asha',
            'email' => 'asha@example.com',
            'subject' => 'Order Issue',
            'message' => 'Trying to replay proof token.',
            'captcha_id' => $captchaId,
            'captcha_token' => $proofToken,
        ])->assertStatus(422);
    }

    public function test_eav_faceted_product_filter_service_and_seeder(): void
    {
        $this->seed(\Database\Seeders\FacetedCatalogSeeder::class);

        // 1. Laptops category returns ONLY RAM & Processor facets (no Size/Fabric)
        DB::enableQueryLog();
        DB::flushQueryLog();
        $laptopsRes = $this->getJson('/api/products?category=laptops')->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(25, $queryCount, 'Expected bounded query count without N+1 queries.');

        $laptopFilters = collect($laptopsRes->json('filters'))->pluck('slug')->all();
        $this->assertSame(['ram', 'processor'], $laptopFilters);
        $this->assertNotContains('size', $laptopFilters);
        $this->assertNotContains('fabric', $laptopFilters);
        $this->assertSame(4, $laptopsRes->json('products.total'));
        $this->assertEquals(849.0, $laptopsRes->json('min_price'));
        $this->assertEquals(1999.0, $laptopsRes->json('max_price'));
        $this->assertSame(['asus', 'lenovo', 'apple'], collect($laptopsRes->json('brands'))->pluck('slug')->all());

        // 2. T-Shirts category returns ONLY Size & Fabric facets (no RAM/Processor)
        $teesRes = $this->getJson('/api/products?category=t-shirts')->assertOk();
        $teeFilters = collect($teesRes->json('filters'))->pluck('slug')->all();
        $this->assertSame(['size', 'fabric'], $teeFilters);
        $this->assertSame(3, $teesRes->json('products.total'));

        // 3. OR logic within same attribute group + multi-select self-exclusion keeps sibling options visible
        $orRes = $this->getJson('/api/products?category=laptops&attributes[ram][]=8gb&attributes[ram][]=16gb')->assertOk();
        $this->assertSame(3, $orRes->json('products.total'));

        $ramOnlyRes = $this->getJson('/api/products?category=laptops&attributes[ram][]=16gb')->assertOk();
        $this->assertSame(2, $ramOnlyRes->json('products.total'));
        $ramGroup = collect($ramOnlyRes->json('filters'))->firstWhere('slug', 'ram');
        $ramValSlugs = collect($ramGroup['values'] ?? [])->pluck('slug')->all();
        $this->assertContains('8gb', $ramValSlugs);
        $this->assertContains('16gb', $ramValSlugs);
        $this->assertContains('32gb', $ramValSlugs);

        // 4. AND logic across different groups (RAM = 16GB AND Brand = ASUS -> ASUS ROG Zephyrus G16 only)
        $andRes = $this->getJson('/api/products?category=laptops&attributes[ram][]=16gb&brands[]=asus')->assertOk();
        $this->assertSame(1, $andRes->json('products.total'));
        $this->assertSame('asus-rog-zephyrus-16', $andRes->json('products.data.0.slug'));

        // 5. Dynamic search matches EAV attribute value ("Cotton")
        $searchRes = $this->getJson('/api/products?q=Cotton')->assertOk();
        $this->assertSame(2, $searchRes->json('products.total'));
    }
}
