<?php

namespace App\Http\Controllers;

use App\Models\Collection;
use App\Models\Product;
use App\Models\Series;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class SitemapController extends Controller
{
    public function index(): Response
    {
        $xml = Cache::remember('seo.sitemap.xml', 3600, function (): string {
            $baseUrl = rtrim((string) config('app.url', 'https://protokeylabs.com'), '/');
            if ($baseUrl === '' || str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1')) {
                $baseUrl = 'https://protokeylabs.com';
            }

            $staticPages = [
                ['loc' => '/', 'priority' => '1.0', 'changefreq' => 'daily'],
                ['loc' => '/shop', 'priority' => '0.9', 'changefreq' => 'daily'],
                ['loc' => '/custom-order', 'priority' => '0.8', 'changefreq' => 'weekly'],
                ['loc' => '/about', 'priority' => '0.6', 'changefreq' => 'monthly'],
                ['loc' => '/contact', 'priority' => '0.6', 'changefreq' => 'monthly'],
                ['loc' => '/shipping-policy', 'priority' => '0.4', 'changefreq' => 'monthly'],
                ['loc' => '/refund-policy', 'priority' => '0.4', 'changefreq' => 'monthly'],
                ['loc' => '/privacy-policy', 'priority' => '0.3', 'changefreq' => 'yearly'],
                ['loc' => '/terms', 'priority' => '0.3', 'changefreq' => 'yearly'],
            ];

            $lines = [
                '<?xml version="1.0" encoding="UTF-8"?>',
                '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
            ];

            foreach ($staticPages as $page) {
                $lines[] = '  <url>';
                $lines[] = '    <loc>' . $this->escapeXml($baseUrl . $page['loc']) . '</loc>';
                $lines[] = '    <changefreq>' . $page['changefreq'] . '</changefreq>';
                $lines[] = '    <priority>' . $page['priority'] . '</priority>';
                $lines[] = '  </url>';
            }

            $products = Product::query()
                ->where('is_active', true)
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->orderByDesc('updated_at')
                ->get(['slug', 'updated_at']);

            foreach ($products as $product) {
                $lines[] = '  <url>';
                $lines[] = '    <loc>' . $this->escapeXml($baseUrl . '/shop/' . $product->slug) . '</loc>';
                if ($product->updated_at) {
                    $lines[] = '    <lastmod>' . $product->updated_at->toAtomString() . '</lastmod>';
                }
                $lines[] = '    <changefreq>weekly</changefreq>';
                $lines[] = '    <priority>0.8</priority>';
                $lines[] = '  </url>';
            }

            $collections = Collection::query()
                ->where('is_active', true)
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->orderByDesc('updated_at')
                ->get(['slug', 'updated_at']);

            foreach ($collections as $collection) {
                $lines[] = '  <url>';
                $lines[] = '    <loc>' . $this->escapeXml($baseUrl . '/collections/' . $collection->slug) . '</loc>';
                if ($collection->updated_at) {
                    $lines[] = '    <lastmod>' . $collection->updated_at->toAtomString() . '</lastmod>';
                }
                $lines[] = '    <changefreq>weekly</changefreq>';
                $lines[] = '    <priority>0.7</priority>';
                $lines[] = '  </url>';
            }

            $seriesList = Series::query()
                ->where('is_active', true)
                ->whereNotNull('slug')
                ->where('slug', '!=', '')
                ->orderBy('sort_order')
                ->get(['slug', 'updated_at']);

            foreach ($seriesList as $series) {
                $lines[] = '  <url>';
                $lines[] = '    <loc>' . $this->escapeXml($baseUrl . '/shop?series=' . rawurlencode($series->slug)) . '</loc>';
                if ($series->updated_at) {
                    $lines[] = '    <lastmod>' . $series->updated_at->toAtomString() . '</lastmod>';
                }
                $lines[] = '    <changefreq>weekly</changefreq>';
                $lines[] = '    <priority>0.6</priority>';
                $lines[] = '  </url>';
            }

            $lines[] = '</urlset>';

            return implode("\n", $lines) . "\n";
        });

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
