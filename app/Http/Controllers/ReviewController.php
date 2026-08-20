<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Review;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function store(Request $request, int $productId): RedirectResponse
    {
        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'title' => 'nullable|string|max:255',
            'body' => 'required|string|min:10',
        ]);

        $user = $request->user();

        // Check if verified buyer
        $hasOrdered = Order::where('user_id', $user->id)
            ->whereHas('items', fn ($q) => $q->where('product_id', $productId))
            ->where('status', 'delivered')
            ->first();

        Review::updateOrCreate(
            ['user_id' => $user->id, 'product_id' => $productId],
            [
                'order_id' => $hasOrdered?->id,
                'rating' => $request->rating,
                'title' => $request->title,
                'body' => $request->body,
                'is_approved' => false, // Requires moderation before public appearance
            ]
        );

        return back()->with('success', 'Thank you! Your review has been submitted for moderation.');
    }
}
