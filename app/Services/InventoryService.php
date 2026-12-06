<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariation;

class InventoryService
{
    public function __construct(protected NotificationService $notificationService) {}
    public function checkStock(int $productId, int $requestedQty, ?int $variationId = null): bool
    {
        if ($variationId !== null) {
            $variation = ProductVariation::where('id', $variationId)
                ->where('product_id', $productId)
                ->first();
            if (!$variation || $variation->stock_qty < $requestedQty) {
                return false;
            }
        }

        $product = Product::find($productId);

        return $product && $product->stock_qty >= $requestedQty;
    }

    public function reserveStock(int $productId, int $qty, ?int $variationId = null): bool
    {
        if ($variationId !== null) {
            $updatedVar = ProductVariation::where('id', $variationId)
                ->where('product_id', $productId)
                ->where('stock_qty', '>=', $qty)
                ->decrement('stock_qty', $qty);

            if ($updatedVar === 0) {
                return false;
            }
        }

        $updatedProd = Product::where('id', $productId)
            ->where('stock_qty', '>=', $qty)
            ->decrement('stock_qty', $qty);

        if ($updatedProd === 0) {
            if ($variationId !== null) {
                ProductVariation::where('id', $variationId)
                    ->where('product_id', $productId)
                    ->increment('stock_qty', $qty);
            }
            return false;
        }

        $freshProduct = Product::find($productId);
        $freshVariation = $variationId !== null ? ProductVariation::find($variationId) : null;
        if ($freshProduct) {
            $this->notificationService->checkAndNotifyProductStock($freshProduct, $freshVariation);
        }

        return true;
    }

    public function releaseStock(int $productId, int $qty, ?int $variationId = null): void
    {
        if ($variationId !== null) {
            ProductVariation::where('id', $variationId)
                ->where('product_id', $productId)
                ->increment('stock_qty', $qty);
        }

        Product::where('id', $productId)->increment('stock_qty', $qty);
    }
}
