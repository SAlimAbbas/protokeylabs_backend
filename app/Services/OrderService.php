<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected CouponService $couponService,
        protected SettingService $settingService,
        protected RazorpayPaymentService $paymentService
    ) {}

    public function createOrder(array $data, ?User $user = null): Order
    {
        return DB::transaction(function () use ($data, $user) {
            $items = $data['items'];
            $subtotal = 0.0;
            $orderItemsData = [];

            foreach ($items as $item) {
                $product = Product::with(['series', 'primaryImage', 'variations'])->findOrFail($item['product_id']);

                $variation = !empty($item['variation_id'])
                    ? \App\Models\ProductVariation::find($item['variation_id'])
                    : (!empty($item['scale']) ? $product->variations->firstWhere('scale', $item['scale']) : null);

                $unitPrice = $variation ? (float) $variation->price : (float) $product->price;
                $sku = $variation ? ($variation->sku ?? $product->sku) : $product->sku;
                $scale = $variation ? $variation->scale : ($item['scale'] ?? '1/6');
                $availableStock = $variation ? $variation->stock_qty : $product->stock_qty;

                if ($availableStock < $item['qty']) {
                    throw new \Exception("Product {$product->name} ({$scale} Scale) does not have sufficient stock ({$availableStock} available).");
                }

                $lineSubtotal = (float) ($unitPrice * $item['qty']);
                $subtotal += $lineSubtotal;

                $orderItemsData[] = [
                    'product_id' => $product->id,
                    'variation_id' => $variation?->id,
                    'product_name' => $product->name,
                    'scale' => $scale,
                    'product_sku' => $sku,
                    'product_image' => $product->primary_image_url,
                    'product_series' => $product->series?->name ?? 'Collector Series',
                    'price' => $unitPrice,
                    'qty' => $item['qty'],
                    'subtotal' => $lineSubtotal,
                ];
            }

            // Coupon calculation
            $discountAmount = 0.0;
            $couponId = null;
            $couponCode = null;

            if (!empty($data['coupon_code'])) {
                $couponRes = $this->couponService->validateCoupon($data['coupon_code'], $subtotal, $user);
                if ($couponRes['valid']) {
                    $discountAmount = $couponRes['discount_amount'];
                    $coupon = $couponRes['coupon'];
                    $couponId = $coupon->id;
                    $couponCode = $coupon->code;
                    $coupon->increment('used_count');
                }
            }

            // Shipping fee calculation
            $freeShippingThreshold = (float) $this->settingService->get('free_shipping_threshold', 75.0);
            $standardShippingFee = (float) $this->settingService->get('shipping_fee_standard', 9.99);
            $expressShippingFee = (float) $this->settingService->get('shipping_fee_express', 24.99);
            $codChargeFee = (float) $this->settingService->get('cod_charge', 2.0);

            $shippingMethod = $data['shipping_method'] ?? 'standard';
            if ($shippingMethod === 'express') {
                $shippingCharge = $expressShippingFee;
            } else {
                $shippingCharge = $subtotal >= $freeShippingThreshold ? 0.0 : $standardShippingFee;
            }

            $paymentMethod = $data['payment_method'] ?? 'razorpay';
            $codCharge = $paymentMethod === 'cod' ? $codChargeFee : 0.0;
            $taxAmount = 0.0;
            $total = max(0, ($subtotal - $discountAmount) + $shippingCharge + $codCharge + $taxAmount);

            // Create Order record
            $order = Order::create([
                'user_id' => $user?->id,
                'guest_email' => $user ? null : ($data['email'] ?? null),
                'status' => 'pending',
                'payment_status' => 'pending',
                'payment_method' => $paymentMethod,
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'shipping_charge' => $shippingCharge,
                'tax_amount' => $taxAmount,
                'total' => $total,
                'cod_charge' => $codCharge,
                'coupon_id' => $couponId,
                'coupon_code' => $couponCode,
                'coupon_discount' => $discountAmount,
                'shipping_name' => $data['shipping_name'],
                'shipping_phone' => $data['shipping_phone'],
                'shipping_address_line1' => $data['shipping_address_line1'],
                'shipping_address_line2' => $data['shipping_address_line2'] ?? null,
                'shipping_city' => $data['shipping_city'],
                'shipping_state' => $data['shipping_state'],
                'shipping_pincode' => $data['shipping_pincode'],
                'shipping_country' => $data['shipping_country'] ?? 'India',
                'shipping_method' => $shippingMethod,
                'customer_notes' => $data['customer_notes'] ?? null,
            ]);

            // Save order items & decrement inventory
            foreach ($orderItemsData as $itemData) {
                $itemData['order_id'] = $order->id;
                OrderItem::create($itemData);
                $this->inventoryService->reserveStock($itemData['product_id'], $itemData['qty']);
            }

            // Initial status history
            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => null,
                'to_status' => 'pending',
                'note' => 'Order initialized by customer checkout.',
            ]);

            return $order;
        });
    }

    public function cancelOrder(Order $order, ?User $user = null, ?string $reason = null): bool
    {
        if (!$order->isCancellable()) {
            return false;
        }

        return DB::transaction(function () use ($order, $user, $reason) {
            $order->status = 'cancelled';
            $order->cancelled_at = now();
            $order->save();

            // Release inventory back
            foreach ($order->items as $item) {
                if ($item->product_id) {
                    $this->inventoryService->releaseStock($item->product_id, $item->qty);
                }
            }

            // If paid, refund payment
            if ($order->payment_status === 'paid' && $order->razorpay_payment_id) {
                $this->paymentService->refundPayment($order->razorpay_payment_id, $order->total);
                $order->payment_status = 'refunded';
                $order->save();
            }

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => 'confirmed',
                'to_status' => 'cancelled',
                'note' => $reason ?? 'Cancelled by customer request.',
            ]);

            return true;
        });
    }
}
