<?php

namespace App\Services;

use App\Http\Resources\CategoryResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\SeriesResource;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\Product;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductFilterService
{
    /**
     * Normalize request inputs into a deterministic filter structure (cache-key safe).
     */
    public function normalizeFilters(Request $request): array
    {
        $rawSearch = $request->input('q') ?? $request->input('search') ?? $request->input('query');
        $search = is_string($rawSearch) && trim($rawSearch) !== ''
            ? mb_substr(trim($rawSearch), 0, 80)
            : null;

        $rawCategory = $request->filled('category')
            ? trim((string) $request->input('category'))
            : null;
        $category = ($rawCategory !== null && $rawCategory !== '' && mb_strlen($rawCategory) <= 80)
            ? $rawCategory
            : null;

        $series = $this->normalizeSlugList($request->input('series'), 20, 80);
        $brands = $this->normalizeSlugList($request->input('brands') ?? $request->input('brand'), 20, 80);

        $rawPriceMin = $request->input('price_min') ?? $request->input('min_price');
        $rawPriceMax = $request->input('price_max') ?? $request->input('max_price');
        $priceMin = is_numeric($rawPriceMin) ? max(0, (float) $rawPriceMin) : null;
        $priceMax = is_numeric($rawPriceMax) ? max(0, (float) $rawPriceMax) : null;

        $ids = [];
        if ($request->filled('ids')) {
            $rawIds = is_array($request->ids) ? $request->ids : explode(',', (string) $request->ids);
            $ids = array_slice(array_values(array_filter(array_map('intval', $rawIds), fn ($id) => $id > 0)), 0, 100);
        }

        // Support attributes[ram][]=16gb, attributes[ram]=16gb,8gb, or JSON attributes (capped at 8 groups x 20 values, slugs <= 80 chars)
        $attributes = [];
        $rawAttributes = $request->input('attributes', []);
        if (is_string($rawAttributes)) {
            $decoded = json_decode($rawAttributes, true);
            $rawAttributes = is_array($decoded) ? $decoded : [];
        }
        if (is_array($rawAttributes)) {
            foreach ($rawAttributes as $attrSlug => $valInput) {
                $cleanAttrSlug = trim((string) $attrSlug);
                if ($cleanAttrSlug === '' || mb_strlen($cleanAttrSlug) > 80) {
                    continue;
                }
                $vals = $this->normalizeSlugList($valInput, 20, 80);
                if (!empty($vals)) {
                    $attributes[$cleanAttrSlug] = $vals;
                    if (count($attributes) >= 8) {
                        break;
                    }
                }
            }
            ksort($attributes);
        }

        $sort = (string) $request->input('sort', 'featured');
        if (!in_array($sort, ['featured', 'price_asc', 'price_desc', 'newest', 'rating'], true)) {
            $sort = 'featured';
        }

        return [
            'search' => $search,
            'category' => $category ?: null,
            'series' => $series,
            'brands' => $brands,
            'price_min' => $priceMin,
            'price_max' => $priceMax,
            'in_stock' => $request->boolean('in_stock'),
            'on_sale' => $request->boolean('on_sale'),
            'has_ids_param' => $request->filled('ids'),
            'ids' => $ids,
            'attributes' => $attributes,
            'sort' => $sort,
            'page' => max(1, (int) $request->input('page', 1)),
            'per_page' => min(48, max(1, (int) $request->input('per_page', 12))),
        ];
    }

    /**
     * Execute paginated product query + dynamic EAV facets, brand counts, and price range.
     */
    public function filterAndBuildFacets(array $filters): array
    {
        $productQuery = $this->buildFilteredQuery($filters)
            ->with([
                'series',
                'category',
                'brand',
                'primaryImage',
                'images',
                'tags',
                'variations',
                'attributeValues.attribute',
            ]);

        match ($filters['sort']) {
            'price_asc' => $productQuery->orderBy('products.price', 'asc'),
            'price_desc' => $productQuery->orderBy('products.price', 'desc'),
            'newest' => $productQuery->orderBy('products.created_at', 'desc'),
            'rating' => $productQuery->withAvg('reviews', 'rating')->orderByDesc('reviews_avg_rating'),
            default => $productQuery->orderBy('products.sort_order')->orderBy('products.is_featured', 'desc'),
        };

        $paginator = $productQuery->paginate($filters['per_page'], ['products.*'], 'page', $filters['page']);

        // Dynamic price bounds for current category/search + active attribute/brand filters (excluding price)
        $inrRate = app(CurrencyRateService::class)->getRateForCurrency('INR') ?: 85.0;
        $priceAgg = $this->buildFilteredQuery($filters, 'price')
            ->selectRaw(
                'MIN(products.price) as min_price, MAX(products.price) as max_price, '
                . 'MIN(COALESCE(products.price_inr, ROUND(products.price * ?, 2))) as min_price_inr, '
                . 'MAX(COALESCE(products.price_inr, ROUND(products.price * ?, 2))) as max_price_inr',
                [$inrRate, $inrRate]
            )
            ->first();

        $minPrice = $priceAgg && $priceAgg->min_price !== null ? (float) floor((float) $priceAgg->min_price) : 0.0;
        $maxPrice = $priceAgg && $priceAgg->max_price !== null ? (float) ceil((float) $priceAgg->max_price) : 0.0;
        $minPriceInr = $priceAgg && $priceAgg->min_price_inr !== null ? round((float) $priceAgg->min_price_inr, 2) : round($minPrice * $inrRate, 2);
        $maxPriceInr = $priceAgg && $priceAgg->max_price_inr !== null ? round((float) $priceAgg->max_price_inr, 2) : round($maxPrice * $inrRate, 2);

        // Dynamic brands facet (self-excluding so user can multi-select brands freely)
        $brandSubquery = $this->buildFilteredQuery($filters, 'brands')->select('products.id');
        $brandsFacet = DB::table('products')
            ->join('brands', 'brands.id', '=', 'products.brand_id')
            ->whereIn('products.id', $brandSubquery)
            ->where('brands.is_active', true)
            ->groupBy('brands.id', 'brands.name', 'brands.slug', 'brands.sort_order')
            ->orderBy('brands.sort_order')
            ->orderBy('brands.name')
            ->select([
                'brands.id',
                'brands.name',
                'brands.slug',
                DB::raw('COUNT(DISTINCT products.id) as count'),
            ])
            ->get()
            ->map(fn ($b) => [
                'id' => (int) $b->id,
                'name' => $b->name,
                'slug' => $b->slug,
                'count' => (int) $b->count,
            ])
            ->values()
            ->all();

        // Dynamic EAV attribute facets (only attributes belonging to the filtered product set)
        $dynamicFilters = $this->buildDynamicAttributeFacets($filters);

        $allSeries = Series::withCount(['products' => fn ($q) => $q->active()])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $allCategories = Category::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return [
            'success' => true,
            'products' => [
                'data' => ProductResource::collection($paginator->items())->resolve(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'filters' => $dynamicFilters,
            'brands' => $brandsFacet,
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'min_price_inr' => $minPriceInr,
            'max_price_inr' => $maxPriceInr,
            'series' => SeriesResource::collection($allSeries)->resolve(),
            'categories' => CategoryResource::collection($allCategories)->resolve(),
        ];
    }

    /**
     * Build the filtered Eloquent Product query. Passing $excludeGroup omits that filter group
     * for Amazon/Flipkart-style multi-select facet aggregation without losing sibling options.
     */
    public function buildFilteredQuery(array $filters, ?string $excludeGroup = null): Builder
    {
        $query = Product::query()->active();

        if (!empty($filters['search'])) {
            $search = $filters['search'];
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

            $query->where(function (Builder $q) use ($escaped) {
                $q->where('products.name', 'like', "%{$escaped}%")
                    ->orWhere('products.short_description', 'like', "%{$escaped}%")
                    ->orWhere('products.description', 'like', "%{$escaped}%")
                    ->orWhereHas('series', fn (Builder $sq) => $sq->where('name', 'like', "%{$escaped}%")->orWhere('slug', 'like', "%{$escaped}%"))
                    ->orWhereHas('category', fn (Builder $cq) => $cq->where('name', 'like', "%{$escaped}%")->orWhere('slug', 'like', "%{$escaped}%"))
                    ->orWhereHas('brand', fn (Builder $bq) => $bq->where('name', 'like', "%{$escaped}%")->orWhere('slug', 'like', "%{$escaped}%"))
                    ->orWhereHas('tags', fn (Builder $tq) => $tq->where('name', 'like', "%{$escaped}%"))
                    ->orWhereHas('attributeValues', fn (Builder $aq) => $aq->where('value', 'like', "%{$escaped}%"));
            });
        }

        if (!empty($filters['has_ids_param'])) {
            if (!empty($filters['ids'])) {
                $query->whereIn('products.id', $filters['ids']);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (!empty($filters['category'])) {
            $categorySlug = $filters['category'];
            $query->whereHas('category', fn (Builder $q) => $q->where('slug', $categorySlug));
        }

        if ($excludeGroup !== 'series' && !empty($filters['series'])) {
            $seriesSlugs = $filters['series'];
            $query->whereHas('series', fn (Builder $q) => $q->whereIn('slug', $seriesSlugs));
        }

        if ($excludeGroup !== 'brands' && !empty($filters['brands'])) {
            $brandSlugs = $filters['brands'];
            $query->whereHas('brand', fn (Builder $q) => $q->whereIn('slug', $brandSlugs));
        }

        if ($excludeGroup !== 'price') {
            if ($filters['price_min'] !== null) {
                $query->where('products.price', '>=', $filters['price_min']);
            }
            if ($filters['price_max'] !== null) {
                $query->where('products.price', '<=', $filters['price_max']);
            }
        }

        if (!empty($filters['in_stock'])) {
            $query->where('products.stock_qty', '>', 0);
        }

        if (!empty($filters['on_sale'])) {
            $query->whereNotNull('products.compare_price')
                ->whereColumn('products.compare_price', '>', 'products.price');
        }

        // EAV dynamic attributes: AND logic across groups, OR logic within same attribute group
        foreach ($filters['attributes'] ?? [] as $attrSlug => $valueSlugs) {
            if ($excludeGroup === "attr:{$attrSlug}" || empty($valueSlugs)) {
                continue;
            }

            $query->whereExists(function ($sub) use ($attrSlug, $valueSlugs) {
                $sub->select(DB::raw(1))
                    ->from('product_attribute_values as pav')
                    ->join('attribute_values as av', 'av.id', '=', 'pav.attribute_value_id')
                    ->join('attributes as attr', 'attr.id', '=', 'av.attribute_id')
                    ->whereColumn('pav.product_id', 'products.id')
                    ->where('attr.slug', $attrSlug)
                    ->whereIn('av.slug', $valueSlugs);
            });
        }

        return $query;
    }

    /**
     * Aggregate only attributes and attribute_values present on matching products,
     * running 1 bulk GROUP BY query for unselected attributes + 1 self-excluding GROUP BY
     * query per actively selected attribute group (zero N+1 queries).
     */
    protected function buildDynamicAttributeFacets(array $filters): array
    {
        $selectedAttrs = $filters['attributes'] ?? [];
        $grouped = [];

        // 1. All unselected attributes computed together in a single SQL GROUP BY query
        $fullMatchSub = $this->buildFilteredQuery($filters)->select('products.id');
        $rows = DB::table('product_attribute_values as pav')
            ->join('attribute_values as av', 'av.id', '=', 'pav.attribute_value_id')
            ->join('attributes as attr', 'attr.id', '=', 'av.attribute_id')
            ->whereIn('pav.product_id', $fullMatchSub)
            ->when(!empty($selectedAttrs), fn ($q) => $q->whereNotIn('attr.slug', array_keys($selectedAttrs)))
            ->groupBy(
                'attr.id',
                'attr.name',
                'attr.slug',
                'attr.type',
                'attr.sort_order',
                'av.id',
                'av.value',
                'av.slug',
                'av.sort_order'
            )
            ->select([
                'attr.id as attr_id',
                'attr.name as attr_name',
                'attr.slug as attr_slug',
                'attr.type as attr_type',
                'attr.sort_order as attr_sort',
                'av.id as val_id',
                'av.value as val_label',
                'av.slug as val_slug',
                'av.sort_order as val_sort',
                DB::raw('COUNT(DISTINCT pav.product_id) as product_count'),
            ])
            ->get();

        foreach ($rows as $row) {
            $slug = $row->attr_slug;
            if (!isset($grouped[$slug])) {
                $grouped[$slug] = [
                    'id' => (int) $row->attr_id,
                    'name' => $row->attr_name,
                    'slug' => $slug,
                    'type' => $row->attr_type,
                    'sort_order' => (int) $row->attr_sort,
                    'values' => [],
                ];
            }
            $grouped[$slug]['values'][] = [
                'id' => (int) $row->val_id,
                'value' => $row->val_label,
                'slug' => $row->val_slug,
                'sort_order' => (int) $row->val_sort,
                'count' => (int) $row->product_count,
            ];
        }

        // 2. Actively selected attribute groups: self-excluding query so sibling options stay multi-selectable
        foreach (array_keys($selectedAttrs) as $activeSlug) {
            $selfExcludedSub = $this->buildFilteredQuery($filters, "attr:{$activeSlug}")->select('products.id');
            $activeRows = DB::table('product_attribute_values as pav')
                ->join('attribute_values as av', 'av.id', '=', 'pav.attribute_value_id')
                ->join('attributes as attr', 'attr.id', '=', 'av.attribute_id')
                ->whereIn('pav.product_id', $selfExcludedSub)
                ->where('attr.slug', $activeSlug)
                ->groupBy(
                    'attr.id',
                    'attr.name',
                    'attr.slug',
                    'attr.type',
                    'attr.sort_order',
                    'av.id',
                    'av.value',
                    'av.slug',
                    'av.sort_order'
                )
                ->select([
                    'attr.id as attr_id',
                    'attr.name as attr_name',
                    'attr.slug as attr_slug',
                    'attr.type as attr_type',
                    'attr.sort_order as attr_sort',
                    'av.id as val_id',
                    'av.value as val_label',
                    'av.slug as val_slug',
                    'av.sort_order as val_sort',
                    DB::raw('COUNT(DISTINCT pav.product_id) as product_count'),
                ])
                ->get();

            foreach ($activeRows as $row) {
                $slug = $row->attr_slug;
                if (!isset($grouped[$slug])) {
                    $grouped[$slug] = [
                        'id' => (int) $row->attr_id,
                        'name' => $row->attr_name,
                        'slug' => $slug,
                        'type' => $row->attr_type,
                        'sort_order' => (int) $row->attr_sort,
                        'values' => [],
                    ];
                }
                $grouped[$slug]['values'][] = [
                    'id' => (int) $row->val_id,
                    'value' => $row->val_label,
                    'slug' => $row->val_slug,
                    'sort_order' => (int) $row->val_sort,
                    'count' => (int) $row->product_count,
                ];
            }
        }

        // Sort attribute groups & values deterministically cleanly removing internal sort_order keys
        $result = array_values($grouped);
        usort($result, fn ($a, $b) => ($a['sort_order'] <=> $b['sort_order']) ?: strcmp($a['name'], $b['name']));

        return array_map(function (array $attrGroup) {
            usort($attrGroup['values'], fn ($a, $b) => ($a['sort_order'] <=> $b['sort_order']) ?: strcmp($a['value'], $b['value']));
            return [
                'id' => $attrGroup['id'],
                'name' => $attrGroup['name'],
                'slug' => $attrGroup['slug'],
                'type' => $attrGroup['type'],
                'values' => array_map(fn ($v) => [
                    'id' => $v['id'],
                    'value' => $v['value'],
                    'slug' => $v['slug'],
                    'count' => $v['count'],
                ], $attrGroup['values']),
            ];
        }, $result);
    }

    protected function normalizeSlugList(mixed $input, int $maxItems = 20, int $maxLength = 80): array
    {
        if (is_array($input)) {
            $raw = $input;
        } elseif (is_string($input) && trim($input) !== '') {
            $raw = explode(',', $input);
        } else {
            return [];
        }

        $cleaned = [];
        foreach ($raw as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $val = trim((string) $item);
            if ($val !== '' && mb_strlen($val) <= $maxLength) {
                $cleaned[] = $val;
            }
        }

        return array_values(array_slice(array_unique($cleaned), 0, $maxItems));
    }
}
