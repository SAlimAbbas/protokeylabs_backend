<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Wishlist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WishlistController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $wishlistProducts = Product::whereHas('wishlist', fn ($q) => $q->where('user_id', $user->id))
            ->with(['series', 'primaryImage'])
            ->get();

        return Inertia::render('Account/Wishlist', [
            'wishlistProducts' => $wishlistProducts,
        ]);
    }

    public function toggle(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['product_id' => 'required|exists:products,id']);

        $user = $request->user();
        $wishlist = Wishlist::where('user_id', $user->id)
            ->where('product_id', $request->product_id)
            ->first();

        if ($wishlist) {
            $wishlist->delete();
            $added = false;
        } else {
            Wishlist::create([
                'user_id' => $user->id,
                'product_id' => $request->product_id,
            ]);
            $added = true;
        }

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'added' => $added]);
        }

        return back();
    }
}
