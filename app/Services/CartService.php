<?php

namespace App\Services;

use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;

class CartService
{
    public function getCart(?User $user, ?string $sessionId): Collection
    {
        $query = CartItem::with(['product.primaryImage', 'product.series']);

        if ($user) {
            $query->where('user_id', $user->id);
        } elseif ($sessionId) {
            $query->where('session_id', $sessionId);
        } else {
            return collect();
        }

        return $query->get();
    }

    public function addItem(?User $user, ?string $sessionId, int $productId, int $qty = 1): CartItem
    {
        $product = Product::findOrFail($productId);
        $qty = min($qty, $product->stock_qty);

        $attributes = $user ? ['user_id' => $user->id, 'product_id' => $productId] : ['session_id' => $sessionId, 'product_id' => $productId];

        $item = CartItem::firstOrNew($attributes);
        $item->qty = min(($item->exists ? $item->qty + $qty : $qty), $product->stock_qty);
        $item->save();

        return $item;
    }

    public function updateQty(?User $user, ?string $sessionId, int $productId, int $qty): ?CartItem
    {
        $query = CartItem::where('product_id', $productId);

        if ($user) {
            $query->where('user_id', $user->id);
        } elseif ($sessionId) {
            $query->where('session_id', $sessionId);
        } else {
            return null;
        }

        $item = $query->first();
        if ($item) {
            if ($qty <= 0) {
                $item->delete();
                return null;
            }
            $product = Product::find($productId);
            $item->qty = min($qty, $product ? $product->stock_qty : $qty);
            $item->save();
        }

        return $item;
    }

    public function removeItem(?User $user, ?string $sessionId, int $productId): bool
    {
        $query = CartItem::where('product_id', $productId);

        if ($user) {
            $query->where('user_id', $user->id);
        } elseif ($sessionId) {
            $query->where('session_id', $sessionId);
        } else {
            return false;
        }

        return (bool) $query->delete();
    }

    public function clearCart(?User $user, ?string $sessionId): void
    {
        if ($user) {
            CartItem::where('user_id', $user->id)->delete();
        } elseif ($sessionId) {
            CartItem::where('session_id', $sessionId)->delete();
        }
    }

    public function mergeGuestCart(User $user, string $sessionId): void
    {
        $guestItems = CartItem::where('session_id', $sessionId)->get();

        foreach ($guestItems as $guestItem) {
            $userItem = CartItem::where('user_id', $user->id)
                ->where('product_id', $guestItem->product_id)
                ->first();

            if ($userItem) {
                $product = Product::find($guestItem->product_id);
                $maxStock = $product ? $product->stock_qty : 99;
                $userItem->qty = min($userItem->qty + $guestItem->qty, $maxStock);
                $userItem->save();
                $guestItem->delete();
            } else {
                $guestItem->user_id = $user->id;
                $guestItem->session_id = null;
                $guestItem->save();
            }
        }
    }
}
