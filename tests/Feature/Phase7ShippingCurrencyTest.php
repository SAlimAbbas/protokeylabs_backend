<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmationMail;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\CurrencyRate;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\Setting;
use App\Models\ShippingZone;
use App\Models\ShippingZoneCountry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase7ShippingCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config()->set('services.countrystatecity.key', 'CSC_TEST_KEY_SECRET_999');
        config()->set('services.exchangerate.key', 'FX_TEST_KEY_SECRET_999');
    }

    protected function makeAdmin(): AdminUser
    {
        return AdminUser::create([
            'name' => 'Phase7 Admin',
            'email' => 'p7-admin@protokeylab.com',
            'password' => Hash::make('VeryStrongAdminPass#2026!'),
            'is_super_admin' => true,
        ]);
    }

    protected function makeCustomer(string $email = 'p7-buyer@example.com'): User
    {
        return User::create([
            'name' => 'Phase7 Buyer',
            'email' => $email,
            'password' => Hash::make('StrongCustomerPass#2026!'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    protected function makeProduct(float $price = 50.0, int $stock = 10): array
    {
        $product = Product::create([
            'name' => 'Goku Resin',
            'slug' => 'goku-resin-' . uniqid(),
            'short_description' => 'Hand-painted statue',
            'description' => 'Detailed 8K statue',
            'price' => $price,
            'stock_qty' => $stock,
            'is_active' => true,
        ]);

        $variation = ProductVariation::create([
            'product_id' => $product->id,
            'scale' => '1/6',
            'scale_label' => '1/6 Scale',
            'height_cm' => 28.0,
            'price' => $price,
            'stock_qty' => $stock,
            'is_default' => true,
        ]);

        return [$product, $variation];
    }

    public function test_geo_countries_and_states_cache_quota_stale_fallback_and_validation(): void
    {
        Http::fake([
            'https://api.countrystatecity.in/v1/countries' => Http::sequence()
                ->push([
                    ['id' => 101, 'name' => 'India', 'iso2' => 'IN', 'phonecode' => '91', 'currency' => 'INR', 'emoji' => '🇮🇳'],
                    ['id' => 233, 'name' => 'United States', 'iso2' => 'US', 'phonecode' => '1', 'currency' => 'USD', 'emoji' => '🇺🇸'],
                    ['id' => 109, 'name' => 'Japan', 'iso2' => 'JP', 'phonecode' => '81', 'currency' => 'JPY', 'emoji' => '🇯🇵'],
                ], 200)
                ->push(['message' => 'upstream down CSC_TEST_KEY_SECRET_999'], 503),
            'https://api.countrystatecity.in/v1/countries/IN/states' => Http::response([
                ['id' => 1, 'name' => 'Maharashtra', 'iso2' => 'MH'],
                ['id' => 2, 'name' => 'Uttar Pradesh', 'iso2' => 'UP'],
            ], 200),
            'https://api.countrystatecity.in/v1/countries/SG/states' => Http::response([], 200),
        ]);

        // 100 visitor calls must trigger only ONE upstream HTTP call to countries
        for ($i = 0; $i < 100; $i++) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.' . ($i + 1)])
                ->withHeaders(['Origin' => 'http://localhost:3000'])
                ->getJson('/api/geo/countries')
                ->assertOk()
                ->assertHeaderMissing('Set-Cookie');
        }
        $countries = $res->json('countries');
        $this->assertCount(3, $countries);
        $this->assertArrayNotHasKey('emoji', $countries[0]);
        $this->assertEquals('+91', $countries[0]['phone_code']);
        $this->assertEquals('INR', $countries[0]['currency']);

        $this->getJson('/api/geo/countries/IN/states')
            ->assertOk()
            ->assertJsonPath('states.0.code', 'MH');

        // Country with no states returns empty array
        $this->getJson('/api/geo/countries/SG/states')
            ->assertOk()
            ->assertExactJson(['success' => true, 'country' => 'SG', 'states' => []]);

        // Invalid iso2 rejected with 422
        $this->getJson('/api/geo/countries/IND/states')->assertStatus(422);
        $this->getJson('/api/geo/countries/1A/states')->assertStatus(422);

        // Exceeding 60/min geo limit from a single IP returns 429
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.220'])->getJson('/api/geo/countries');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.220'])->getJson('/api/geo/countries')->assertStatus(429);

        // Exactly 1 countries request + 1 IN states + 1 SG states = 3 upstream requests across 103 API calls
        Http::assertSentCount(3);

        // Stale fallback when fresh cache expires and upstream fails (sequence #2 = 503)
        Cache::forget('geo:countries:fresh');
        $staleRes = $this->withServerVariables(['REMOTE_ADDR' => '10.99.99.1'])
            ->getJson('/api/geo/countries')
            ->assertOk();
        $this->assertCount(3, $staleRes->json('countries'));
    }

    public function test_geo_countries_falls_back_to_saved_zone_countries_when_cold_cache_and_upstream_down(): void
    {
        $zone = ShippingZone::create(['name' => 'Asia', 'standard_rate_usd' => 8.0, 'is_active' => true]);
        ShippingZoneCountry::create(['zone_id' => $zone->id, 'country_iso2' => 'IN', 'country_name' => 'India']);

        Http::fake([
            'https://api.countrystatecity.in/*' => Http::response([], 500),
        ]);

        $res = $this->getJson('/api/geo/countries')->assertOk();
        $this->assertEquals('IN', $res->json('countries.0.iso2'));
        $this->assertEquals('India', $res->json('countries.0.name'));
    }

    public function test_rates_refresh_command_currency_filtering_stale_preservation_quota_and_no_secret_leaks(): void
    {
        Http::fake([
            'https://api.countrystatecity.in/v1/countries' => Http::response([
                ['name' => 'India', 'iso2' => 'IN', 'phonecode' => '91', 'currency' => 'INR'],
                ['name' => 'Japan', 'iso2' => 'JP', 'phonecode' => '81', 'currency' => 'JPY'],
            ], 200),
            'https://v6.exchangerate-api.com/v6/FX_TEST_KEY_SECRET_999/latest/USD' => Http::sequence()
                ->push([
                    'result' => 'success',
                    'conversion_rates' => [
                        'USD' => 1,
                        'INR' => 84.5,
                        'JPY' => 151.2,
                        'XYZ' => 9.99,
                    ],
                ], 200)
                ->push(['error' => 'quota FX_TEST_KEY_SECRET_999'], 429)
                ->push(['error' => 'upstream down FX_TEST_KEY_SECRET_999'], 500),
        ]);

        Artisan::call('rates:refresh');
        $this->assertDatabaseHas('currency_rates', ['code' => 'INR']);
        $this->assertDatabaseHas('currency_rates', ['code' => 'JPY']);

        // 100 visitor calls cause zero extra exchangerate upstream calls and at most 1 geo upstream call
        for ($i = 0; $i < 100; $i++) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => '10.20.0.' . ($i + 1)])
                ->withHeaders(['Origin' => 'http://localhost:3000'])
                ->getJson('/api/currency/rates')
                ->assertOk()
                ->assertHeaderMissing('Set-Cookie');
        }
        $this->assertArrayHasKey('INR', $res->json('rates'));
        $this->assertArrayHasKey('JPY', $res->json('rates'));
        $this->assertArrayNotHasKey('XYZ', $res->json('rates'));

        // Failed upstream (sequence #2 = 429) keeps prior good table cleanly
        Artisan::call('rates:refresh');
        $this->assertDatabaseHas('currency_rates', ['code' => 'INR']);
        $this->assertEquals(84.5, (float) CurrencyRate::where('code', 'INR')->value('rate'));

        // Secret keys must never leak in responses or logs even when admin manually triggers refresh failure (#3 = 500)
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');
        $errRes = $this->postJson('/api/admin/currency-rates/refresh')->assertStatus(502);
        $this->assertStringNotContainsString('FX_TEST_KEY_SECRET_999', $errRes->getContent());

        $logPath = storage_path('logs/laravel.log');
        if (file_exists($logPath)) {
            $tail = file_get_contents($logPath);
            $this->assertStringNotContainsString('FX_TEST_KEY_SECRET_999', (string) $tail);
            $this->assertStringNotContainsString('CSC_TEST_KEY_SECRET_999', (string) $tail);
        }
    }

    public function test_detect_endpoint_respects_trusted_proxies_only(): void
    {
        config(['trustedproxy.proxies' => null]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->getJson('/api/geo/detect', ['CF-IPCountry' => 'IN'])
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie')
            ->assertJsonPath('country', null);

        // Configure explicit trusted proxy CIDR/IP
        config(['trustedproxy.proxies' => ['10.20.0.5']]);
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.0.5'])
            ->getJson('/api/geo/detect', ['CF-IPCountry' => 'IN'])
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie')
            ->assertJsonPath('country', 'IN');

        // Untrusted remote IP still cannot spoof CF-IPCountry even when trustedproxy.proxies is set
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->getJson('/api/geo/detect', ['CF-IPCountry' => 'IN'])
            ->assertOk()
            ->assertJsonPath('country', null);

        config(['trustedproxy.proxies' => null]);
    }

    public function test_shipping_zones_uniqueness_move_quote_checkout_cod_and_saved_currency_invoice(): void
    {
        Mail::fake();
        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['admin'], 'sanctum');

        CurrencyRate::create(['code' => 'USD', 'rate' => 1.0, 'fetched_at' => now()]);
        CurrencyRate::create(['code' => 'INR', 'rate' => 84.0, 'fetched_at' => now()]);
        CurrencyRate::create(['code' => 'FR', 'rate' => 1.0, 'fetched_at' => now()]);
        CurrencyRate::create(['code' => 'EUR', 'rate' => 0.92, 'fetched_at' => now()]);

        // Guests & customers blocked from admin shipping endpoints
        auth()->forgetGuards();
        Sanctum::actingAs($this->makeCustomer('p7-c1@example.com'), ['customer'], 'sanctum');
        $this->getJson('/api/admin/shipping-zones')->assertStatus(403);

        Sanctum::actingAs($admin, ['admin'], 'sanctum');
        $z1 = $this->postJson('/api/admin/shipping-zones', [
            'name' => 'India Express',
            'standard_rate_usd' => 5.0,
            'express_rate_usd' => 15.0,
            'free_shipping_threshold_usd' => 100.0,
            'estimated_days_min' => 2,
            'estimated_days_max' => 5,
            'cod_allowed' => true,
            'is_active' => true,
            'countries' => [['iso2' => 'IN', 'name' => 'India']],
        ])->assertStatus(201);
        $z1Id = $z1->json('zone.id');

        // Duplicate country IN in Zone 2 blocked unless move_existing_countries is true
        $this->postJson('/api/admin/shipping-zones', [
            'name' => 'Europe No COD',
            'standard_rate_usd' => 18.0,
            'express_rate_usd' => null,
            'free_shipping_threshold_usd' => null,
            'estimated_days_min' => 7,
            'estimated_days_max' => 14,
            'cod_allowed' => false,
            'is_active' => true,
            'countries' => [
                ['iso2' => 'IN', 'name' => 'India'],
                ['iso2' => 'FR', 'name' => 'France'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('countries');

        // Zone 2 without IN succeeds cleanly
        $z2 = $this->postJson('/api/admin/shipping-zones', [
            'name' => 'Europe No COD',
            'standard_rate_usd' => 18.0,
            'express_rate_usd' => null,
            'free_shipping_threshold_usd' => null,
            'estimated_days_min' => 7,
            'estimated_days_max' => 14,
            'cod_allowed' => false,
            'is_active' => true,
            'countries' => [['iso2' => 'FR', 'name' => 'France']],
        ])->assertStatus(201);
        $z2Id = $z2->json('zone.id');

        // Explicit move reassigns FR back or IN -> z2
        $this->putJson("/api/admin/shipping-zones/{$z2Id}", [
            'name' => 'Europe + JP',
            'standard_rate_usd' => 18.0,
            'express_rate_usd' => null,
            'free_shipping_threshold_usd' => null,
            'estimated_days_min' => 7,
            'estimated_days_max' => 14,
            'cod_allowed' => false,
            'is_active' => true,
            'move_existing_countries' => true,
            'countries' => [
                ['iso2' => 'FR', 'name' => 'France'],
                ['iso2' => 'IN', 'name' => 'India'],
            ],
        ])->assertOk();
        $this->assertDatabaseHas('shipping_zone_countries', ['zone_id' => $z2Id, 'country_iso2' => 'IN']);

        // Move IN back to z1 explicitly so z1 has IN again
        $this->putJson("/api/admin/shipping-zones/{$z1Id}", [
            'name' => 'India Express',
            'standard_rate_usd' => 5.0,
            'express_rate_usd' => 15.0,
            'free_shipping_threshold_usd' => 100.0,
            'estimated_days_min' => 2,
            'estimated_days_max' => 5,
            'cod_allowed' => true,
            'is_active' => true,
            'move_existing_countries' => true,
            'countries' => [['iso2' => 'IN', 'name' => 'India']],
        ])->assertOk();

        // Update FR zone back to FR only
        $this->putJson("/api/admin/shipping-zones/{$z2Id}", [
            'name' => 'Europe No COD',
            'standard_rate_usd' => 18.0,
            'express_rate_usd' => null,
            'free_shipping_threshold_usd' => null,
            'estimated_days_min' => 7,
            'estimated_days_max' => 14,
            'cod_allowed' => false,
            'is_active' => true,
            'countries' => [['iso2' => 'FR', 'name' => 'France']],
        ])->assertOk();

        $this->assertTrue(AuditLog::where('action', 'shipping_zone.created')->exists());

        [$product, $variation] = $this->makeProduct(50.0, 10);
        $buyer = $this->makeCustomer('p7-buyer2@example.com');
        Sanctum::actingAs($buyer, ['customer'], 'sanctum');

        // France COD rejected (422) and France express rejected (422)
        config()->set('services.razorpay.online_enabled', true);
        $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Jean',
            'shipping_phone' => '+33123456789',
            'shipping_address_line1' => '10 Rue de Rivoli',
            'shipping_city' => 'Paris',
            'shipping_state' => 'IDF',
            'shipping_pincode' => '75001',
            'shipping_country' => 'FR',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(422)->assertJsonValidationErrors('payment_method');

        $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Jean',
            'shipping_phone' => '+33123456789',
            'shipping_address_line1' => '10 Rue de Rivoli',
            'shipping_city' => 'Paris',
            'shipping_state' => 'IDF',
            'shipping_pincode' => '75001',
            'shipping_country' => 'FR',
            'shipping_method' => 'express',
            'payment_method' => 'razorpay',
        ])->assertStatus(422)->assertJsonValidationErrors('shipping_method');

        // India subtotal >= 100 triggers zone free shipping threshold (shipping = 0.0)
        $freeQuote = $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 2]],
            'shipping_country' => 'IN',
        ])->assertOk();
        $this->assertEquals(0.0, (float) $freeQuote->json('quote.shipping_charge'));

        // Unlisted country DE rejected at quote & checkout when ship_to_unlisted_countries is false
        $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_country' => 'DE',
        ])->assertStatus(422)->assertJsonValidationErrors('shipping_country');

        $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Test Buyer',
            'shipping_phone' => '+49123456789',
            'shipping_address_line1' => '1 Berlin Way',
            'shipping_city' => 'Berlin',
            'shipping_state' => 'BE',
            'shipping_pincode' => '10115',
            'shipping_country' => 'DE',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertStatus(422);

        // France: COD rejected, express rejected, quote returns cod_allowed=false & no express option
        $frQuote = $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_country' => 'FR',
            'display_currency' => 'EUR',
        ])->assertOk();
        $this->assertFalse($frQuote->json('quote.cod_allowed'));
        $this->assertCount(1, $frQuote->json('quote.shipping_options'));
        $this->assertEquals(18.0, (float) $frQuote->json('quote.shipping_charge'));

        // India COD order with INR rate = 84.0 saves iso2, fx_rate, display_currency, display_total
        $orderRes = $this->postJson('/api/checkout', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_name' => 'Aarav',
            'shipping_phone' => '+919876543210',
            'shipping_address_line1' => '42 MG Road',
            'shipping_city' => 'Mumbai',
            'shipping_state' => 'Maharashtra',
            'shipping_state_code' => 'MH',
            'shipping_pincode' => '400001',
            'shipping_country' => 'India',
            'shipping_country_code' => 'IN',
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
            'display_currency' => 'INR',
        ])->assertOk();

        $order = Order::where('order_number', $orderRes->json('order_number'))->firstOrFail();
        $this->assertEquals('IN', $order->shipping_country_code);
        $this->assertEquals('MH', $order->shipping_state_code);
        $this->assertEquals('INR', $order->display_currency);
        $this->assertEquals(84.0, (float) $order->fx_rate);
        // Total = 50 + 5 (IN standard rate) + 2 (cod) = 57 USD -> 57 * 84 = 4788.00 INR
        $this->assertEquals(57.0, (float) $order->total);
        $this->assertEquals(4788.0, (float) $order->display_total);

        // Even if live FX rate changes later, invoice & email keep the order's saved fx_rate & display_total
        CurrencyRate::where('code', 'INR')->update(['rate' => 95.0]);
        $this->get("/api/account/orders/{$order->order_number}/invoice")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $invoiceHtml = view('invoices.order', ['order' => $order->fresh('items')])->render();
        $this->assertStringContainsString('$57.00 USD', $invoiceHtml);
        $this->assertStringContainsString('Order total', $invoiceHtml);
        $this->assertStringContainsString('57.00 USD', $invoiceHtml);
        $this->assertStringContainsString('Cash to pay on delivery:', $invoiceHtml);
        $this->assertStringContainsString('INR 4,788.00 (rate 84, fixed at order time)', $invoiceHtml);

        $mailHtml = (new OrderConfirmationMail($order->fresh('items')))->render();
        $this->assertStringContainsString('Total Charged (USD): $57.00 USD', $mailHtml);
        $this->assertStringContainsString('Order total 57.00 USD', $mailHtml);
        $this->assertStringContainsString('Cash to pay on delivery: INR 4,788.00 (rate 84, fixed at order time)', $mailHtml);

        Mail::assertQueued(OrderConfirmationMail::class);

        // Enabling ship_to_unlisted_countries allows DE via global fallback
        Setting::updateOrCreate(['key' => 'ship_to_unlisted_countries'], ['value' => '1', 'group' => 'shipping', 'is_public' => true]);
        Cache::forget('setting.ship_to_unlisted_countries');
        $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_country' => 'DE',
        ])->assertOk()->assertJsonPath('quote.zone_name', 'Default global fallback');
    }

    public function test_env_example_files_contain_no_secrets_keys_or_tokens(): void
    {
        foreach ([base_path('.env.example'), dirname(base_path()) . '/frontend/.env.example'] as $path) {
            if (!is_file($path)) {
                continue;
            }
            foreach (preg_split('/\r?\n/', (string) file_get_contents($path)) as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                if (preg_match('/^([A-Z0-9_]*_(?:KEY|SECRET|TOKEN))\s*=\s*(.*)$/', $trimmed, $m)) {
                    $this->assertSame(
                        '',
                        trim($m[2], " \t\r\n\"'"),
                        "{$path} must leave {$m[1]} empty."
                    );
                }
            }
        }
    }

    public function test_rates_endpoint_preserves_saved_currencies_when_geo_service_fails_and_caches_empty(): void
    {
        CurrencyRate::create(['code' => 'USD', 'rate' => 1.0, 'fetched_at' => now()]);
        CurrencyRate::create(['code' => 'INR', 'rate' => 83.5, 'fetched_at' => now()]);
        CurrencyRate::create(['code' => 'EUR', 'rate' => 0.92, 'fetched_at' => now()]);

        $zone = ShippingZone::create([
            'name' => 'Zone Fallback Test',
            'standard_rate_usd' => 10.0,
            'estimated_days_min' => 4,
            'estimated_days_max' => 8,
            'cod_allowed' => true,
            'is_active' => true,
        ]);
        ShippingZoneCountry::create([
            'zone_id' => $zone->id,
            'country_iso2' => 'IN',
            'country_name' => 'India',
        ]);

        Cache::flush();

        Http::fake([
            'https://api.countrystatecity.in/*' => Http::response(['error' => 'upstream down'], 500),
        ]);

        $res = $this->getJson('/api/currency/rates')
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie');

        $rates = $res->json('rates');
        $this->assertArrayHasKey('USD', $rates);
        $this->assertArrayHasKey('INR', $rates);
        $this->assertArrayHasKey('EUR', $rates);
        $this->assertEquals(83.5, (float) $rates['INR']);
        $this->assertEquals(0.92, (float) $rates['EUR']);
    }

    public function test_shipping_countries_endpoint_returns_only_active_zone_countries_unless_unlisted_allowed(): void
    {
        $activeZone = ShippingZone::create([
            'name' => 'Active Zone',
            'standard_rate_usd' => 5.0,
            'estimated_days_min' => 3,
            'estimated_days_max' => 6,
            'cod_allowed' => true,
            'is_active' => true,
        ]);
        ShippingZoneCountry::create(['zone_id' => $activeZone->id, 'country_iso2' => 'IN', 'country_name' => 'India']);
        ShippingZoneCountry::create(['zone_id' => $activeZone->id, 'country_iso2' => 'FR', 'country_name' => 'France']);

        $inactiveZone = ShippingZone::create([
            'name' => 'Paused Zone',
            'standard_rate_usd' => 15.0,
            'estimated_days_min' => 5,
            'estimated_days_max' => 10,
            'cod_allowed' => false,
            'is_active' => false,
        ]);
        ShippingZoneCountry::create(['zone_id' => $inactiveZone->id, 'country_iso2' => 'DE', 'country_name' => 'Germany']);

        Cache::put('geo:countries:fresh', [
            ['iso2' => 'FR', 'name' => 'France', 'phone_code' => '+33', 'currency' => 'EUR'],
            ['iso2' => 'DE', 'name' => 'Germany', 'phone_code' => '+49', 'currency' => 'EUR'],
            ['iso2' => 'IN', 'name' => 'India', 'phone_code' => '+91', 'currency' => 'INR'],
            ['iso2' => 'JP', 'name' => 'Japan', 'phone_code' => '+81', 'currency' => 'JPY'],
        ], now()->addDay());

        $res = $this->withHeaders(['Origin' => 'http://localhost:3000'])
            ->getJson('/api/shipping/countries')
            ->assertOk()
            ->assertHeaderMissing('Set-Cookie');

        $isos = collect($res->json('countries'))->pluck('iso2')->all();
        $this->assertEquals(['FR', 'IN'], $isos);
        $this->assertNotContains('JP', $isos);
        $this->assertNotContains('DE', $isos);

        // Enabling ship_to_unlisted_countries expands selectable list to all geo countries
        Setting::updateOrCreate(['key' => 'ship_to_unlisted_countries'], ['value' => '1', 'group' => 'shipping', 'is_public' => true]);
        Cache::forget('setting.ship_to_unlisted_countries');
        \App\Support\CatalogCache::bump();

        $allRes = $this->getJson('/api/shipping/countries')->assertOk();
        $allIsos = collect($allRes->json('countries'))->pluck('iso2')->all();
        $this->assertContains('JP', $allIsos);
        $this->assertContains('IN', $allIsos);
    }

    public function test_quote_without_country_returns_shipping_required_with_no_made_up_fees_or_estimates(): void
    {
        [$product, $variation] = $this->makeProduct(79.99, 10);

        $res = $this->postJson('/api/checkout/quote', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => 1]],
            'shipping_method' => 'standard',
            'payment_method' => 'cod',
        ])->assertOk();

        $res->assertJsonPath('quote.shipping_required', true)
            ->assertJsonPath('quote.shipping_charge', null)
            ->assertJsonPath('quote.cod_charge', 0)
            ->assertJsonPath('quote.estimated_days_min', null)
            ->assertJsonPath('quote.estimated_days_max', null)
            ->assertJsonPath('quote.shipping_options', [])
            ->assertJsonPath('quote.total', 79.99);
    }
}
