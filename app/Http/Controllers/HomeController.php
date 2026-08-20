<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Series;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $featuredProducts = Product::with(['series', 'primaryImage'])
            ->active()
            ->featured()
            ->orderBy('sort_order')
            ->take(8)
            ->get();

        $heroProduct = $featuredProducts->first() ?? Product::with(['series', 'primaryImage'])->active()->first();

        $seriesList = Series::withCount(['products' => fn ($q) => $q->active()])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        return Inertia::render('Home', [
            'heroProduct' => $heroProduct,
            'featuredProducts' => $featuredProducts,
            'seriesList' => $seriesList,
        ]);
    }
}
