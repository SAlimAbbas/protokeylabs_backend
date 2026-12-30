<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Product;
use App\Models\Series;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SitemapSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_xml_is_valid_and_includes_only_active_public_entries(): void
    {
        Cache::forget('seo.sitemap.xml');
        config(['app.url' => 'https://protokeylabs.com']);

        $activeSeries = Series::create([
            'name' => 'Jujutsu Kaisen',
            'slug' => 'jujutsu-kaisen',
            'is_active' => true,
        ]);

        Product::create([
            'name' => 'Active Figure',
            'slug' => 'active-figure',
            'price' => 120.00,
            'price_inr' => 10000.00,
            'short_description' => 'Active figure.',
            'description' => '<p>Active.</p>',
            'stock_qty' => 2,
            'is_active' => true,
            'series_id' => $activeSeries->id,
        ]);

        Product::create([
            'name' => 'Hidden Figure',
            'slug' => 'hidden-figure',
            'price' => 90.00,
            'price_inr' => 7500.00,
            'short_description' => 'Hidden figure.',
            'description' => '<p>Hidden.</p>',
            'stock_qty' => 1,
            'is_active' => false,
        ]);

        Collection::create([
            'name' => 'Featured Drops',
            'slug' => 'featured-drops',
            'type' => 'manual',
            'is_active' => true,
        ]);

        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));

        $body = $response->getContent();
        $this->assertIsString($body);
        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, 'sitemap.xml must be valid XML');
        $this->assertSame('urlset', $xml->getName());

        $this->assertStringContainsString('https://protokeylabs.com/', $body);
        $this->assertStringContainsString('https://protokeylabs.com/shop/active-figure', $body);
        $this->assertStringContainsString('https://protokeylabs.com/collections/featured-drops', $body);
        $this->assertStringContainsString('https://protokeylabs.com/shop?series=jujutsu-kaisen', $body);
        $this->assertStringNotContainsString('hidden-figure', $body);
    }
}
