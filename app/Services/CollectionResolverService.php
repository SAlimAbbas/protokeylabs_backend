<?php

namespace App\Services;

use App\Http\Resources\ProductResource;
use App\Models\Collection;
use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

class CollectionResolverService
{
    public function baseProductQuery(Collection $collection, bool $withCardRelations = true): Builder
    {
        $relations = $withCardRelations
            ? ['series', 'primaryImage', 'images', 'variations']
            : ['primaryImage'];

        $query = Product::with($relations)->active();

        return match ($collection->type) {
            'manual' => $query
                ->join('collection_product', 'products.id', '=', 'collection_product.product_id')
                ->where('collection_product.collection_id', $collection->id)
                ->select('products.*')
                ->orderBy('collection_product.position'),

            'series' => $collection->source_id
                ? $query->where('series_id', $collection->source_id)->orderBy('sort_order')
                : $query->whereRaw('1 = 0'),

            'category' => $collection->source_id
                ? $query->where('category_id', $collection->source_id)->orderBy('sort_order')
                : $query->whereRaw('1 = 0'),

            'tag' => $collection->source_id
                ? $query->whereHas('tags', fn (Builder $q) => $q->where('product_tags.id', $collection->source_id))
                    ->orderBy('sort_order')
                : $query->whereRaw('1 = 0'),

            default => $this->applyRule($query, (string) $collection->rule),
        };
    }

    protected function applyRule(Builder $query, string $rule): Builder
    {
        return match ($rule) {
            'new_arrivals' => $query->where('is_new_arrival', true)->orderByDesc('created_at'),

            'sale' => $query->whereNotNull('compare_price')
                ->whereColumn('compare_price', '>', 'price')
                ->orderBy('sort_order'),

            'featured' => $query->where('is_featured', true)->orderBy('sort_order'),

            'bestsellers' => $this->applyBestsellerRule($query),

            default => $query->whereRaw('1 = 0'),
        };
    }

    protected function applyBestsellerRule(Builder $query): Builder
    {
        $cutoff = now()->subDays(90);

        $sales = DB::table('order_items')
            ->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->join('products', 'order_items.product_id', '=', 'products.id')
            ->where('orders.payment_status', 'paid')
            ->whereNotIn('orders.status', ['cancelled', 'refunded'])
            ->where('orders.created_at', '>=', $cutoff)
            ->where('products.is_active', true)
            ->whereNull('products.deleted_at')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, SUM(order_items.qty) as total_sold')
            ->orderByDesc('total_sold')
            ->pluck('order_items.product_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if (empty($sales)) {
            return $query->where('is_featured', true)->orderBy('sort_order');
        }

        $query->whereIn('products.id', $sales);

        // Preserve descending total_sold ordering cross-driver (SQLite & MySQL) without DB-specific FIELD().
        $caseParts = [];
        foreach ($sales as $idx => $pid) {
            $caseParts[] = 'WHEN ' . ((int) $pid) . ' THEN ' . $idx;
        }

        return $query->orderByRaw('CASE products.id ' . implode(' ', $caseParts) . ' ELSE 999999 END');
    }

    public function resolveHomeProducts(Collection $collection): array
    {
        $limit = min(48, max(1, (int) ($collection->product_limit ?: 12)));
        $items = $this->baseProductQuery($collection)->take($limit)->get();

        return ProductResource::collection($items)->resolve();
    }

    public function paginateCollection(Collection $collection, Request $request): LengthAwarePaginator
    {
        $query = $this->baseProductQuery($collection);

        // Additional storefront filters when browsing /collections/{slug}
        if ($request->filled('q')) {
            $search = mb_substr(trim((string) $request->input('q')), 0, 80);
            if ($search !== '') {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $query->where(function (Builder $q) use ($escaped) {
                    $q->where('products.name', 'like', "%{$escaped}%")
                        ->orWhere('products.short_description', 'like', "%{$escaped}%");
                });
            }
        }

        if ($request->filled('series')) {
            $seriesSlugs = array_slice(array_filter(array_map('trim', explode(',', (string) $request->input('series')))), 0, 20);
            if (!empty($seriesSlugs)) {
                $query->whereHas('series', fn (Builder $q) => $q->whereIn('slug', $seriesSlugs));
            }
        }

        if ($request->filled('category')) {
            $query->whereHas('category', fn (Builder $q) => $q->where('slug', (string) $request->input('category')));
        }

        if ($request->filled('max_price') && is_numeric($request->input('max_price'))) {
            $query->where('products.price', '<=', (float) $request->input('max_price'));
        }

        if ($request->boolean('in_stock')) {
            $query->where('products.stock_qty', '>', 0);
        }

        if ($request->boolean('on_sale')) {
            $query->whereNotNull('products.compare_price')
                ->whereColumn('products.compare_price', '>', 'products.price');
        }

        // Only override base ordering if caller requests explicit sort other than 'collection' / 'featured'
        $sort = $request->input('sort');
        if ($sort && $sort !== 'featured') {
            $query->reorder();
            match ($sort) {
                'price_asc' => $query->orderBy('products.price', 'asc'),
                'price_desc' => $query->orderBy('products.price', 'desc'),
                'newest' => $query->orderByDesc('products.created_at'),
                'rating' => $query->withAvg('reviews', 'rating')->orderByDesc('reviews_avg_rating'),
                default => null,
            };
        }

        $perPage = min(48, max(1, (int) $request->input('per_page', 12)));

        return $query->paginate($perPage);
    }

    /**
     * Batch check which active collections have at least one active product and resolve cover fallback.
     *
     * @param SupportCollection<int, Collection> $collections
     * @return array<int, array<string, mixed>>
     */
    public function resolveCollectionTiles(SupportCollection $collections): array
    {
        $tiles = [];
        foreach ($collections as $collection) {
            if (!$collection->is_active) {
                continue;
            }

            $firstProduct = $this->baseProductQuery($collection, false)->first();
            if (!$firstProduct) {
                continue;
            }

            $coverUrl = $collection->cover_image ?: $firstProduct->primary_image_url;
            $tiles[] = [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'description' => $collection->description,
                'cover_image' => app(CloudinaryService::class)->applyWatermarkToUrl($coverUrl),
                'href' => '/collections/' . $collection->slug,
            ];
        }

        return $tiles;
    }
}
