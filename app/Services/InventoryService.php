<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function checkStock(int $productId, int $requestedQty): bool
    {
        $product = Product::find($productId);
        return $product && $product->stock_qty >= $requestedQty;
    }

    public function reserveStock(int $productId, int $qty): void
    {
        Product::where('id', $productId)->decrement('stock_qty', $qty);
    }

    public function releaseStock(int $productId, int $qty): void
    {
        Product::where('id', $productId)->increment('stock_qty', $qty);
    }
}
