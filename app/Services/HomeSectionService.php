<?php

namespace App\Services;

use App\Http\Resources\SeriesResource;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Faq;
use App\Models\HomeSection;
use App\Models\Product;
use App\Models\Review;
use App\Models\Series;
use App\Support\SafeLink;

class HomeSectionService
{
    public function __construct(
        protected CollectionResolverService $collectionResolver,
        protected ?CloudinaryService $cloudinaryService = null
    ) {}

    protected function cloudinary(): CloudinaryService
    {
        return $this->cloudinaryService ??= app(CloudinaryService::class);
    }

    /**
     * Build ordered, filtered banners and resolved homepage sections for GET /api/home.
     * Omits any section that resolves to empty content, using batched lookups to keep query count bounded.
     */
    public function buildHomePayload(): array
    {
        $rawBanners = Banner::activeScheduled()
            ->orderBy('sort_order')
            ->take(Banner::MAX_ACTIVE)
            ->get();

        $sections = HomeSection::where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $seriesList = Series::withCount(['products' => fn ($q) => $q->active()])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        // Batch load collections referenced across product_grid, product_carousel, and collection_tiles
        $referencedCollectionIds = collect();
        foreach ($sections as $sec) {
            if ($sec->collection_id) {
                $referencedCollectionIds->push((int) $sec->collection_id);
            }
            if ($sec->type === 'collection_tiles' && is_array($sec->config['collection_ids'] ?? null)) {
                foreach ($sec->config['collection_ids'] as $cid) {
                    $referencedCollectionIds->push((int) $cid);
                }
            }
        }
        $collectionsById = $referencedCollectionIds->unique()->isNotEmpty()
            ? Collection::whereIn('id', $referencedCollectionIds->unique()->all())
                ->where('is_active', true)
                ->get()
                ->keyBy('id')
            : collect();

        $slugMaps = $this->buildSlugMaps($rawBanners, $sections, $seriesList, $collectionsById);

        $banners = $rawBanners->map(function (Banner $b) use ($slugMaps) {
            $link = SafeLink::resolve(
                $b->link_type,
                $b->link_target,
                $b->link_url,
                (bool) $b->open_in_new_tab,
                $slugMaps
            );

            return [
                'id' => $b->id,
                'title' => $b->title,
                'alt' => $b->title,
                'desktop_url' => $this->cloudinary()->applyWatermarkToUrl($b->desktop_image),
                'mobile_url' => $this->cloudinary()->applyWatermarkToUrl($b->mobile_image),
                'href' => $link['href'],
                'external' => $link['external'],
                'open_in_new_tab' => $link['open_in_new_tab'],
            ];
        })->values()->all();

        $resolvedProductCache = [];
        $resolveCollectionProducts = function (Collection $collection) use (&$resolvedProductCache): array {
            if (!isset($resolvedProductCache[$collection->id])) {
                $resolvedProductCache[$collection->id] = $this->collectionResolver->resolveHomeProducts($collection);
            }

            return $resolvedProductCache[$collection->id];
        };

        $resolvedSeries = SeriesResource::collection($seriesList)->resolve();
        $testimonials = null;
        $faqs = null;

        $resolvedSections = [];
        foreach ($sections as $section) {
            $item = $this->resolveSection(
                $section,
                $banners,
                $resolvedSeries,
                $collectionsById,
                $resolveCollectionProducts,
                $slugMaps,
                $testimonials,
                $faqs
            );
            if ($item !== null) {
                $resolvedSections[] = $item;
            }
        }

        // Compatibility fallback: expose featuredProducts from the first resolved product section (or empty array)
        $featuredProducts = [];
        foreach ($resolvedSections as $sec) {
            if (in_array($sec['type'], ['product_carousel', 'product_grid'], true) && !empty($sec['products'])) {
                $featuredProducts = $sec['products'];
                break;
            }
        }

        return [
            'banners' => $banners,
            'sections' => $resolvedSections,
            'seriesList' => $resolvedSeries,
            'featuredProducts' => $featuredProducts,
        ];
    }

    protected function resolveSection(
        HomeSection $section,
        array $banners,
        array $resolvedSeries,
        \Illuminate\Support\Collection $collectionsById,
        callable $resolveCollectionProducts,
        array $slugMaps,
        ?array &$testimonials,
        ?array &$faqs
    ): ?array {
        $config = is_array($section->config) ? $section->config : [];

        switch ($section->type) {
            case 'banner_hero':
                if (empty($banners)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'banner_hero',
                    'title' => $section->title,
                    'subtitle' => $section->subtitle,
                    'banners' => $banners,
                ];

            case 'series_strip':
                if (empty($resolvedSeries)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'series_strip',
                    'title' => $section->title,
                    'subtitle' => $section->subtitle,
                    'series' => $resolvedSeries,
                ];

            case 'statement':
                $headline = trim((string) ($config['headline'] ?? $section->title ?? ''));
                if ($headline === '') {
                    return null;
                }
                $link = SafeLink::resolve(
                    $config['link_type'] ?? 'none',
                    $config['link_target'] ?? null,
                    $config['link_url'] ?? null,
                    (bool) ($config['open_in_new_tab'] ?? false),
                    $slugMaps
                );
                return [
                    'id' => $section->id,
                    'type' => 'statement',
                    'title' => $section->title,
                    'subtitle' => $section->subtitle,
                    'headline' => $headline,
                    'link_label' => isset($config['link_label']) ? trim((string) $config['link_label']) : null,
                    'href' => $link['href'],
                    'external' => $link['external'],
                    'open_in_new_tab' => $link['open_in_new_tab'],
                ];

            case 'collection_tiles':
                $ids = array_values(array_unique(array_map('intval', (array) ($config['collection_ids'] ?? []))));
                $orderedCollections = collect($ids)
                    ->map(fn ($id) => $collectionsById->get($id))
                    ->filter();
                $tiles = $this->collectionResolver->resolveCollectionTiles($orderedCollections);
                if (empty($tiles)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'collection_tiles',
                    'title' => $section->title ?: 'Collections',
                    'subtitle' => $section->subtitle,
                    'tiles' => $tiles,
                ];

            case 'product_grid':
            case 'product_carousel':
                $collection = $section->collection_id ? $collectionsById->get((int) $section->collection_id) : null;
                if (!$collection) {
                    return null;
                }
                $products = $resolveCollectionProducts($collection);
                if (empty($products)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => $section->type,
                    'title' => $section->title ?: $collection->name,
                    'subtitle' => $section->subtitle,
                    'collection' => [
                        'id' => $collection->id,
                        'name' => $collection->name,
                        'slug' => $collection->slug,
                        'href' => '/collections/' . $collection->slug,
                    ],
                    'products' => $products,
                ];

            case 'promo_tiles':
                $rawTiles = array_slice((array) ($config['tiles'] ?? []), 0, 4);
                $tiles = [];
                foreach ($rawTiles as $tile) {
                    if (!is_array($tile)) {
                        continue;
                    }
                    $desktopImg = trim((string) ($tile['desktop_image'] ?? $tile['image'] ?? ''));
                    if ($desktopImg === '') {
                        continue;
                    }
                    $link = SafeLink::resolve(
                        $tile['link_type'] ?? 'none',
                        $tile['link_target'] ?? null,
                        $tile['link_url'] ?? null,
                        (bool) ($tile['open_in_new_tab'] ?? false),
                        $slugMaps
                    );
                    $tiles[] = [
                        'label' => isset($tile['label']) ? trim((string) $tile['label']) : null,
                        'desktop_url' => $this->cloudinary()->applyWatermarkToUrl($desktopImg),
                        'mobile_url' => $this->cloudinary()->applyWatermarkToUrl(trim((string) ($tile['mobile_image'] ?? '')) ?: $desktopImg),
                        'alt' => trim((string) ($tile['alt'] ?? $tile['label'] ?? 'Promotional showcase')),
                        'href' => $link['href'],
                        'external' => $link['external'],
                        'open_in_new_tab' => $link['open_in_new_tab'],
                    ];
                }
                if (empty($tiles)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'promo_tiles',
                    'title' => $section->title,
                    'subtitle' => $section->subtitle,
                    'tiles' => $tiles,
                ];

            case 'wide_banner':
                $desktopImg = trim((string) ($config['desktop_image'] ?? ''));
                $mobileImg = trim((string) ($config['mobile_image'] ?? '')) ?: $desktopImg;
                if ($desktopImg === '') {
                    return null;
                }
                $link = SafeLink::resolve(
                    $config['link_type'] ?? 'none',
                    $config['link_target'] ?? null,
                    $config['link_url'] ?? null,
                    (bool) ($config['open_in_new_tab'] ?? false),
                    $slugMaps
                );
                return [
                    'id' => $section->id,
                    'type' => 'wide_banner',
                    'title' => $section->title,
                    'subtitle' => $section->subtitle,
                    'alt' => trim((string) ($config['alt'] ?? $section->title ?? 'Studio feature')),
                    'desktop_url' => $this->cloudinary()->applyWatermarkToUrl($desktopImg),
                    'mobile_url' => $this->cloudinary()->applyWatermarkToUrl($mobileImg),
                    'href' => $link['href'],
                    'external' => $link['external'],
                    'open_in_new_tab' => $link['open_in_new_tab'],
                ];

            case 'testimonials':
                if ($testimonials === null) {
                    $testimonials = Review::with(['user:id,name', 'product:id,name,slug'])
                        ->where('is_approved', true)
                        ->where(function ($q) {
                            $q->where('is_verified', true)
                                ->orWhere(function ($sub) {
                                    $sub->whereNotNull('order_id')
                                        ->whereHas('user', fn ($u) => $u->whereNotNull('email_verified_at'));
                                });
                        })
                        ->latest()
                        ->take(6)
                        ->get()
                        ->map(fn (Review $r) => [
                            'id' => $r->id,
                            'rating' => (int) $r->rating,
                            'title' => $r->title,
                            'body' => $r->body,
                            'author_name' => $r->author_name ?: ($r->user?->name ?: 'Verified collector'),
                            'product_name' => $r->product?->name,
                            'product_slug' => $r->product?->slug,
                            'created_at' => $r->created_at?->toDateString(),
                        ])
                        ->values()
                        ->all();
                }
                // Hide testimonials if fewer than 3 approved verified reviews exist.
                if (count($testimonials) < 3) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'testimonials',
                    'title' => $section->title ?: 'Collector reviews',
                    'subtitle' => $section->subtitle,
                    'reviews' => $testimonials,
                ];

            case 'faq':
                if ($faqs === null) {
                    $faqs = Faq::where('is_active', true)
                        ->orderBy('sort_order')
                        ->get(['id', 'question', 'answer'])
                        ->toArray();
                }
                if (empty($faqs)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'faq',
                    'title' => $section->title ?: 'Frequently asked questions',
                    'subtitle' => $section->subtitle,
                    'faqs' => $faqs,
                ];

            case 'usp_strip':
                $items = [];
                foreach (array_slice((array) ($config['items'] ?? []), 0, 4) as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $heading = trim((string) ($entry['title'] ?? ''));
                    if ($heading === '') {
                        continue;
                    }
                    $items[] = [
                        'title' => $heading,
                        'detail' => isset($entry['detail']) ? trim((string) $entry['detail']) : null,
                    ];
                }
                if (empty($items)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'usp_strip',
                    'title' => $section->title,
                    'subtitle' => $section->subtitle,
                    'items' => $items,
                ];

            case 'commission_cta':
                $rawHref = (string) ($config['href'] ?? '/custom-order');
                $href = SafeLink::isValidCustomUrl($rawHref) ? $rawHref : '/custom-order';
                return [
                    'id' => $section->id,
                    'type' => 'commission_cta',
                    'title' => $section->title ?: 'Custom character commissions',
                    'subtitle' => $section->subtitle ?: 'Submit reference art, choose scale and finish preferences, and request a sculpted quote from our workshop.',
                    'cta_label' => trim((string) ($config['cta_label'] ?? 'Request custom quote')) ?: 'Request custom quote',
                    'href' => $href,
                ];

            case 'workshop_gallery':
                $images = [];
                foreach (array_slice((array) ($config['images'] ?? []), 0, 24) as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $url = trim((string) ($entry['url'] ?? ''));
                    if ($url === '' || !SafeLink::isValidCustomUrl($url)) {
                        continue;
                    }
                    $aspect = (string) ($entry['aspect'] ?? 'auto');
                    if (!in_array($aspect, ['auto', 'portrait', 'landscape', 'square'], true)) {
                        $aspect = 'auto';
                    }
                    $images[] = [
                        'url' => $this->cloudinary()->applyWatermarkToUrl($url),
                        'caption' => isset($entry['caption']) && trim((string) $entry['caption']) !== ''
                            ? mb_substr(trim((string) $entry['caption']), 0, 140)
                            : null,
                        'aspect' => $aspect,
                    ];
                }
                if (empty($images)) {
                    return null;
                }
                return [
                    'id' => $section->id,
                    'type' => 'workshop_gallery',
                    'title' => $section->title ?: 'Inside our workshop',
                    'subtitle' => $section->subtitle ?: '8K UV resin printing, post-curing, and multi-layer airbrush finishing in Kanpur.',
                    'images' => $images,
                ];

            default:
                return null;
        }
    }

    protected function buildSlugMaps(
        \Illuminate\Support\Collection $banners,
        \Illuminate\Support\Collection $sections,
        \Illuminate\Support\Collection $seriesList,
        \Illuminate\Support\Collection $collectionsById
    ): array {
        $maps = [
            'series' => [],
            'collection' => [],
            'category' => [],
            'product' => [],
        ];

        foreach ($seriesList as $s) {
            $maps['series'][(string) $s->id] = $s->slug;
            $maps['series'][$s->slug] = $s->slug;
        }
        foreach ($collectionsById as $c) {
            $maps['collection'][(string) $c->id] = $c->slug;
            $maps['collection'][$c->slug] = $c->slug;
        }

        // Gather any additional numeric category/product/collection/series targets referenced in banners/sections
        $neededCategories = [];
        $neededProducts = [];
        $neededCollections = [];

        $collectTarget = function (?string $type, mixed $target) use (&$neededCategories, &$neededProducts, &$neededCollections, &$maps): void {
            if (!is_string($type) || !is_scalar($target)) {
                return;
            }
            $t = trim((string) $target);
            if ($t === '' || !is_numeric($t)) {
                return;
            }
            $id = (int) $t;
            match ($type) {
                'category' => $neededCategories[] = $id,
                'product' => $neededProducts[] = $id,
                'collection' => isset($maps['collection'][(string) $id]) ? null : ($neededCollections[] = $id),
                default => null,
            };
        };

        foreach ($banners as $b) {
            $collectTarget($b->link_type, $b->link_target);
        }
        foreach ($sections as $sec) {
            $cfg = is_array($sec->config) ? $sec->config : [];
            $collectTarget($cfg['link_type'] ?? null, $cfg['link_target'] ?? null);
            foreach ((array) ($cfg['tiles'] ?? []) as $tile) {
                if (is_array($tile)) {
                    $collectTarget($tile['link_type'] ?? null, $tile['link_target'] ?? null);
                }
            }
        }

        if (!empty($neededCollections)) {
            foreach (Collection::whereIn('id', array_unique($neededCollections))->pluck('slug', 'id') as $id => $slug) {
                $maps['collection'][(string) $id] = $slug;
            }
        }
        if (!empty($neededCategories)) {
            foreach (Category::whereIn('id', array_unique($neededCategories))->pluck('slug', 'id') as $id => $slug) {
                $maps['category'][(string) $id] = $slug;
            }
        }
        if (!empty($neededProducts)) {
            foreach (Product::whereIn('id', array_unique($neededProducts))->pluck('slug', 'id') as $id => $slug) {
                $maps['product'][(string) $id] = $slug;
            }
        }

        return $maps;
    }
}
