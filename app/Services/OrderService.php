<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        protected InventoryService $inventoryService,
        protected CouponService $couponService,
        protected SettingService $settingService,
        protected RazorpayPaymentService $paymentService,
        protected AuditService $auditService
    ) {}

    public function createOrder(array $data, ?User $user = null): Order
    {
        return DB::transaction(function () use ($data, $user) {
            $paymentMethod = $data['payment_method'] ?? 'cod';

            if ($paymentMethod === 'cod' && !(bool) $this->settingService->get('cod_enabled', true)) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Cash on Delivery is currently disabled.'],
                ]);
            }

            if ($paymentMethod === 'razorpay' && !$this->paymentService->isOnlineEnabled()) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Online payments are currently disabled. Please choose Cash on Delivery.'],
                ]);
            }

            $guestEmail = $user ? null : strtolower(trim((string) ($data['shipping_email'] ?? $data['email'] ?? '')));
            if (!$user && $guestEmail === '') {
                throw ValidationException::withMessages([
                    'shipping_email' => ['Email address is required for guest checkout.'],
                ]);
            }

            // Merge duplicate line items (product_id + variation_id + scale) so split lines cannot bypass stock or per-line caps
            $mergedItems = [];
            foreach ($data['items'] as $rawItem) {
                $pid = (int) $rawItem['product_id'];
                $vid = !empty($rawItem['variation_id']) ? (int) $rawItem['variation_id'] : null;
                $scale = !empty($rawItem['scale']) ? (string) $rawItem['scale'] : null;
                $key = "{$pid}:" . ($vid ?? 'none') . ':' . ($scale ?? 'none');

                if (!isset($mergedItems[$key])) {
                    $mergedItems[$key] = [
                        'product_id' => $pid,
                        'variation_id' => $vid,
                        'scale' => $scale,
                        'qty' => (int) $rawItem['qty'],
                    ];
                } else {
                    $mergedItems[$key]['qty'] += (int) $rawItem['qty'];
                }

                if ($mergedItems[$key]['qty'] > 10) {
                    throw ValidationException::withMessages([
                        'items' => ['Maximum quantity per line item is 10.'],
                    ]);
                }
            }

            if (count($mergedItems) > 20) {
                throw ValidationException::withMessages([
                    'items' => ['Maximum 20 distinct line items per order.'],
                ]);
            }

            $subtotal = 0.0;
            $orderItemsData = [];

            foreach ($mergedItems as $item) {
                $product = Product::with(['series', 'primaryImage'])
                    ->where('id', $item['product_id'])
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (!$product) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more selected products are unavailable.'],
                    ]);
                }

                $variation = null;
                if ($item['variation_id'] !== null) {
                    $variation = $product->variations()
                        ->where('id', $item['variation_id'])
                        ->lockForUpdate()
                        ->first();

                    if (!$variation) {
                        throw ValidationException::withMessages([
                            'items' => ['Selected product variation does not belong to this product.'],
                        ]);
                    }
                } elseif ($item['scale'] !== null) {
                    $variation = $product->variations()
                        ->where('scale', $item['scale'])
                        ->lockForUpdate()
                        ->first();
                }

                if (!$this->inventoryService->reserveStock($product->id, $item['qty'], $variation?->id)) {
                    throw ValidationException::withMessages([
                        'items' => ["Insufficient stock for {$product->name}."],
                    ]);
                }

                $unitPrice = $variation ? (float) $variation->price : (float) $product->price;
                $sku = $variation ? ($variation->sku ?? $product->sku) : $product->sku;
                $scale = $variation ? $variation->scale : ($item['scale'] ?? '1/6');
                $lineSubtotal = round($unitPrice * $item['qty'], 2);
                $subtotal = round($subtotal + $lineSubtotal, 2);

                $orderItemsData[] = [
                    'product_id' => $product->id,
                    'variation_id' => $variation?->id,
                    'product_name' => $product->name,
                    'scale' => $scale,
                    'product_sku' => $sku,
                    'product_image' => $product->primaryImage?->url ?? '',
                    'product_series' => $product->series?->name ?? 'ProtoKeyLabs',
                    'price' => $unitPrice,
                    'qty' => $item['qty'],
                    'subtotal' => $lineSubtotal,
                ];
            }

            // Coupon calculation with row lock and atomic usage increment
            $discountAmount = 0.0;
            $couponId = null;
            $couponCode = null;

            if (!empty($data['coupon_code'])) {
                $lockedCoupon = Coupon::where('code', strtoupper(trim((string) $data['coupon_code'])))
                    ->lockForUpdate()
                    ->first();

                if (!$lockedCoupon) {
                    throw ValidationException::withMessages([
                        'coupon_code' => ['Coupon code not recognized.'],
                    ]);
                }

                $couponRes = $this->couponService->validateCoupon($lockedCoupon->code, $subtotal, $user, $guestEmail);
                if (!$couponRes['valid']) {
                    throw ValidationException::withMessages([
                        'coupon_code' => [$couponRes['message']],
                    ]);
                }

                $incremented = Coupon::where('id', $lockedCoupon->id)
                    ->where(function ($q) {
                        $q->whereNull('usage_limit')
                          ->orWhereColumn('used_count', '<', 'usage_limit');
                    })
                    ->increment('used_count');

                if ($incremented === 0) {
                    throw ValidationException::withMessages([
                        'coupon_code' => ['This coupon has reached its maximum usage limit.'],
                    ]);
                }

                $discountAmount = (float) $couponRes['discount_amount'];
                $couponId = $lockedCoupon->id;
                $couponCode = $lockedCoupon->code;
            }

            // Server-side shipping and COD calculation
            $freeShippingThreshold = (float) $this->settingService->get('free_shipping_threshold', 75.0);
            $standardShippingFee = (float) $this->settingService->get('shipping_fee_standard', 9.99);
            $expressShippingFee = (float) $this->settingService->get('shipping_fee_express', 24.99);
            $codChargeFee = (float) $this->settingService->get('cod_charge', 2.0);

            $shippingMethod = $data['shipping_method'] ?? 'standard';
            $shippingCharge = $shippingMethod === 'express'
                ? $expressShippingFee
                : ($subtotal >= $freeShippingThreshold ? 0.0 : $standardShippingFee);

            $codCharge = $paymentMethod === 'cod' ? $codChargeFee : 0.0;
            $taxAmount = 0.0;
            $total = round(max(0, ($subtotal - $discountAmount) + $shippingCharge + $codCharge + $taxAmount), 2);

            $order = Order::create([
                'user_id' => $user?->id,
                'guest_email' => $user ? null : $guestEmail,
                'status' => $paymentMethod === 'cod' ? 'confirmed' : 'pending',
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
                'confirmed_at' => $paymentMethod === 'cod' ? now() : null,
                'expires_at' => $paymentMethod === 'razorpay' ? now()->addMinutes(30) : null,
            ]);

            foreach ($orderItemsData as $itemData) {
                $itemData['order_id'] = $order->id;
                OrderItem::create($itemData);
            }

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => null,
                'to_status' => $order->status,
                'note' => $paymentMethod === 'cod'
                    ? 'Order confirmed (Cash on Delivery).'
                    : 'Order initialized awaiting online payment.',
            ]);

            return $order;
        });
    }

    public function cancelOrder(Order $order, ?User $user = null, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($order, $user, $reason) {
            $locked = Order::with('items')
                ->where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$locked || !$locked->isCancellable()) {
                return false;
            }

            $fromStatus = $locked->status;
            $locked->status = 'cancelled';
            $locked->cancelled_at = now();
            $locked->save();

            foreach ($locked->items as $item) {
                if ($item->product_id) {
                    $this->inventoryService->releaseStock($item->product_id, $item->qty, $item->variation_id);
                }
            }

            if ($locked->coupon_id) {
                Coupon::where('id', $locked->coupon_id)
                    ->where('used_count', '>', 0)
                    ->decrement('used_count');
            }

            if ($locked->payment_status === 'paid' && $locked->razorpay_payment_id) {
                $refundId = $this->paymentService->refundPayment($locked->razorpay_payment_id, (float) $locked->total);
                if ($refundId) {
                    $locked->payment_status = 'refunded';
                    $locked->refund_id = $refundId;
                    $locked->refunded_at = now();
                    $locked->save();

                    $this->auditService->log(
                        action: 'order.refunded',
                        actorType: $user ? 'user' : 'system',
                        actorId: $user?->id,
                        actorEmail: $user?->email,
                        targetType: 'order',
                        targetId: $locked->id,
                        metadata: ['order_number' => $locked->order_number, 'refund_id' => $refundId]
                    );
                } else {
                    $this->auditService->log(
                        action: 'order.refund_failed',
                        actorType: $user ? 'user' : 'system',
                        actorId: $user?->id,
                        actorEmail: $user?->email,
                        targetType: 'order',
                        targetId: $locked->id,
                        metadata: ['order_number' => $locked->order_number]
                    );
                }
            }

            OrderStatusHistory::create([
                'order_id' => $locked->id,
                'from_status' => $fromStatus,
                'to_status' => 'cancelled',
                'note' => $reason ?: 'Cancelled by customer request.',
            ]);

            return true;
        });
    }

    public function expireUnpaidOrders(): int
    {
        $expiredIds = Order::where('status', 'pending')
            ->where('payment_status', 'pending')
            ->where('payment_method', 'razorpay')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->pluck('id');

        $count = 0;
        foreach ($expiredIds as $id) {
            DB::transaction(function () use ($id, &$count) {
                $locked = Order::with('items')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (
                    !$locked
                    || $locked->status !== 'pending'
                    || $locked->payment_status !== 'pending'
                    || $locked->expires_at === null
                    || $locked->expires_at->isFuture()
                ) {
                    return;
                }

                $locked->status = 'cancelled';
                $locked->cancelled_at = now();
                $locked->save();

                foreach ($locked->items as $item) {
                    if ($item->product_id) {
                        $this->inventoryService->releaseStock($item->product_id, $item->qty, $item->variation_id);
                    }
                }

                if ($locked->coupon_id) {
                    Coupon::where('id', $locked->coupon_id)
                        ->where('used_count', '>', 0)
                        ->decrement('used_count');
                }

                OrderStatusHistory::create([
                    'order_id' => $locked->id,
                    'from_status' => 'pending',
                    'to_status' => 'cancelled',
                    'note' => 'Unpaid order expired after 30 minutes; inventory released.',
                ]);

                $count++;
            });
        }

        return $count;
    }
}
