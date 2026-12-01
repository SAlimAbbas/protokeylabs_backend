<?php

namespace Tests\Feature;

use App\Mail\ContactMessageMail;
use App\Models\AdminUser;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase3UxTest extends TestCase
{
    use RefreshDatabase;

    public function test_honeypot_blocks_contact_and_registration_silently(): void
    {
        $contactResp = $this->postJson('/api/contact', [
            'name' => 'Bot',
            'email' => 'bot@example.com',
            'subject' => 'Spam',
            'message' => 'This is automated spam content.',
            '_honey' => 'filled-by-bot',
        ]);

        $contactResp->assertOk()->assertJson(['status' => 'success']);
        $this->assertDatabaseCount('contact_messages', 0);

        $registerResp = $this->postJson('/api/auth/register', [
            'name' => 'Bot User',
            'email' => 'botreg@example.com',
            'password' => 'StrongPass#2026!',
            'password_confirmation' => 'StrongPass#2026!',
            '_honey' => 'trap',
        ]);

        $registerResp->assertOk()->assertJson(['status' => 'success']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_turnstile_enforced_when_secret_is_configured(): void
    {
        config(['services.turnstile.secret' => 'test-turnstile-secret']);

        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::sequence()
                ->push(['success' => false], 200)
                ->push(['success' => true], 200),
        ]);

        // Missing token -> 422
        $missing = $this->postJson('/api/contact', [
            'name' => 'Aarav',
            'email' => 'aarav@example.com',
            'subject' => 'Question',
            'message' => 'Checking collector pre-order details.',
        ]);
        $missing->assertStatus(422);
        $this->assertDatabaseCount('contact_messages', 0);

        // Failed challenge -> 422
        $failed = $this->postJson('/api/contact', [
            'name' => 'Aarav',
            'email' => 'aarav@example.com',
            'subject' => 'Question',
            'message' => 'Checking collector pre-order details.',
            'cf-turnstile-response' => 'bad-token',
        ]);
        $failed->assertStatus(422);
        $this->assertDatabaseCount('contact_messages', 0);

        // Passed challenge -> 200
        Mail::fake();
        $ok = $this->postJson('/api/contact', [
            'name' => 'Aarav',
            'email' => 'aarav@example.com',
            'subject' => 'Question',
            'message' => 'Checking collector pre-order details.',
            'cf-turnstile-response' => 'good-token',
        ]);
        $ok->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseCount('contact_messages', 1);
    }

    public function test_products_on_sale_filter_returns_discounted_items_only(): void
    {
        Product::create([
            'name' => 'Discounted Statue',
            'slug' => 'discounted-statue',
            'short_description' => 'On sale',
            'description' => 'Marked down figure.',
            'price' => 4999.00,
            'compare_price' => 6499.00,
            'sku' => 'PKL-SALE-1',
            'stock_qty' => 5,
            'is_active' => true,
        ]);

        Product::create([
            'name' => 'Regular Statue',
            'slug' => 'regular-statue',
            'short_description' => 'Full price',
            'description' => 'Full price figure.',
            'price' => 5500.00,
            'compare_price' => null,
            'sku' => 'PKL-REG-1',
            'stock_qty' => 5,
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/products?on_sale=1');
        $response->assertOk()->assertJson(['success' => true]);

        $slugs = collect($response->json('products.data'))->pluck('slug')->all();
        $this->assertSame(['discounted-statue'], $slugs);
    }

    public function test_contact_queues_mail_and_admin_can_list_contact_messages(): void
    {
        Mail::fake();
        Setting::create(['key' => 'support_email', 'value' => 'studio@protokeylab.com', 'group' => 'general']);

        $resp = $this->postJson('/api/contact', [
            'name' => 'Rohan Verma',
            'email' => 'rohan@example.com',
            'subject' => 'Custom Scale Question',
            'message' => 'Can you sculpt a 1/4 resin figure with diorama base?',
        ]);

        $resp->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseHas('contact_messages', [
            'email' => 'rohan@example.com',
            'subject' => 'Custom Scale Question',
        ]);

        Mail::assertQueued(ContactMessageMail::class, function (ContactMessageMail $mail) {
            return $mail->hasTo('studio@protokeylab.com')
                && $mail->contactMessage->email === 'rohan@example.com';
        });

        // Customer / unauthenticated denied on admin endpoint
        $this->getJson('/api/admin/contact-messages')->assertStatus(401);

        $customer = User::create([
            'name' => 'Customer',
            'email' => 'cust-p3@example.com',
            'password' => Hash::make('StrongPass#2026!'),
        ]);
        Sanctum::actingAs($customer, ['customer'], 'sanctum');
        $this->getJson('/api/admin/contact-messages')->assertStatus(403);

        $admin = AdminUser::create([
            'name' => 'Admin P3',
            'email' => 'admin-p3@protokeylab.com',
            'password' => Hash::make('VeryStrongAdminPass#2026!'),
            'is_super_admin' => true,
        ]);
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        $adminResp = $this->getJson('/api/admin/contact-messages');
        $adminResp->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonPath('messages.0.email', 'rohan@example.com');
    }
}
