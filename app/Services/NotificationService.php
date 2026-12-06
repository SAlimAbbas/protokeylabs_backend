<?php

namespace App\Services;

use App\Models\AdminNotification;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\UserNotification;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    public const LOW_STOCK_THRESHOLD = 5;

    public function notifyAdmin(
        string $type,
        string $title,
        string $message,
        ?string $link = null,
        array $data = []
    ): ?AdminNotification {
        try {
            return AdminNotification::create([
                'type' => substr($type, 0, 64),
                'title' => substr($title, 0, 180),
                'message' => $message,
                'link' => $link,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to persist admin notification.', [
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function notifyUser(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?string $link = null,
        array $data = []
    ): ?UserNotification {
        if ($userId <= 0) {
            return null;
        }

        try {
            return UserNotification::create([
                'user_id' => $userId,
                'type' => substr($type, 0, 64),
                'title' => substr($title, 0, 180),
                'message' => $message,
                'link' => $link,
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to persist user notification.', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function checkAndNotifyProductStock(Product $product, ?ProductVariation $variation = null): void
    {
        $qty = $variation ? (int) $variation->stock_qty : (int) $product->stock_qty;
        if ($qty > self::LOW_STOCK_THRESHOLD) {
            return;
        }

        $isOut = $qty <= 0;
        $type = $isOut ? 'out_of_stock' : 'low_stock';
        $label = $variation
            ? "{$product->name} ({$variation->scale})"
            : $product->name;

        $dedupe = AdminNotification::query()
            ->where('type', $type)
            ->whereNull('read_at')
            ->where('data->product_id', $product->id)
            ->when(
                $variation !== null,
                fn ($q) => $q->where('data->variation_id', $variation->id),
                fn ($q) => $q->whereNull('data->variation_id')
            )
            ->exists();

        if ($dedupe) {
            return;
        }

        $this->notifyAdmin(
            type: $type,
            title: $isOut ? "Out of stock: {$label}" : "Low stock ({$qty} left): {$label}",
            message: $isOut
                ? "{$label} has reached 0 units in inventory and cannot be ordered until restocked."
                : "{$label} has only {$qty} unit" . ($qty === 1 ? '' : 's') . ' remaining in stock.',
            link: '/admin/products',
            data: [
                'product_id' => $product->id,
                'variation_id' => $variation?->id,
                'stock_qty' => $qty,
            ]
        );
    }
}
