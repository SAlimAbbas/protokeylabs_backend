<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Models\Series;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ShopController extends Controller
{
    public function index(Request $request): Response
    {
        $query = Product::with(['series', 'primaryImage'])->active();

        // Search query
        if ($request->filled('q')) {
            $search = $request->input('q');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('short_description', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // Series filter (multiple slugs allowed)
        if ($request->filled('series')) {
            $seriesSlugs = is_array($request->series) ? $request->series : explode(',', $request->series);
            $query->whereHas('series', fn ($q) => $q->whereIn('slug', $seriesSlugs));
        }

        // Category filter
        if ($request->filled('category')) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $request->category));
        }

        // Price range
        if ($request->filled('min_price')) {
            $query->where('price', '>=', (float) $request->min_price);
        }
        if ($request->filled('max_price')) {
            $query->where('price', '<=', (float) $request->max_price);
        }

        // In-stock only
        if ($request->boolean('in_stock')) {
            $query->where('stock_qty', '>', 0);
        }

        // Sorting
        $sort = $request->input('sort', 'featured');
        match ($sort) {
            'price_asc' => $query->orderBy('price', 'asc'),
            'price_desc' => $query->orderBy('price', 'desc'),
            'newest' => $query->orderBy('created_at', 'desc'),
            'rating' => $query->withAvg('reviews', 'rating')->orderByDesc('reviews_avg_rating'),
            default => $query->orderBy('sort_order')->orderBy('is_featured', 'desc'),
        };

        $products = $query->paginate(12)->withQueryString();

        $allSeries = Series::withCount(['products' => fn ($q) => $q->active()])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $allCategories = Category::where('is_active', true)->orderBy('sort_order')->get();

        return Inertia::render('Shop/Index', [
            'products' => $products,
            'series' => $allSeries,
            'categories' => $allCategories,
            'filters' => $request->only(['q', 'series', 'category', 'min_price', 'max_price', 'in_stock', 'sort']),
        ]);
    }

    public function show(string $slug): Response
    {
        $product = Product::with(['series', 'category', 'images', 'tags', 'reviews.user'])
            ->where('slug', $slug)
            ->active()
            ->firstOrFail();

        // Increment view count
        $product->increment('view_count');

        $relatedProducts = Product::with(['series', 'primaryImage'])
            ->active()
            ->where('id', '!=', $product->id)
            ->where(function ($q) use ($product) {
                if ($product->series_id) {
                    $q->where('series_id', $product->series_id);
                }
            })
            ->take(4)
            ->get();

        return Inertia::render('Shop/Show', [
            'product' => $product,
            'relatedProducts' => $relatedProducts,
        ]);
    }
}
