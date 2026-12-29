<?php

namespace App\Services;

use App\Mail\OrderConfirmationMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\AdminUser;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class OrderService
{
    private const ALLOWED_ADMIN_TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'shipped', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
        'refunded' => [],
    ];

    public function __construct(
        protected InventoryService $inventoryService,
        protected CouponService $couponService,
        protected SettingService $settingService,
        protected RazorpayPaymentService $paymentService,
        protected AuditService $auditService,
        protected ShippingService $shippingService,
        protected CurrencyRateService $currencyRateService,
        protected NotificationService $notificationService
    ) {}

    public function createOrder(array $data, ?User $user = null): Order
    {
        return DB::transaction(function () use ($data, $user) {
            $paymentMethod = $data['payment_method'] ?? 'cod';
            $shippingMethod = $data['shipping_method'] ?? 'standard';

            $shippingPolicy = $this->shippingService->resolveForCountry(
                (string) ($data['shipping_country'] ?? ''),
                $data['shipping_country_code'] ?? null
            );

            $globalCodEnabled = (bool) $this->settingService->get('cod_enabled', true);
            if ($paymentMethod === 'cod' && (!$globalCodEnabled || !$shippingPolicy['cod_allowed'])) {
                throw ValidationException::withMessages([
                    'payment_method' => ['Cash on Delivery is not available for this shipping destination.'],
                ]);
            }

            if ($shippingMethod === 'express' && $shippingPolicy['express_rate_usd'] === null) {
                throw ValidationException::withMessages([
                    'shipping_method' => ['Express shipping is not available for this shipping destination.'],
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

            // Merge duplicate line items (product_id + variation_id) so split lines cannot bypass stock or per-line caps
            $mergedItems = [];
            foreach ($data['items'] as $rawItem) {
                $pid = (int) $rawItem['product_id'];
                $vid = !empty($rawItem['variation_id']) ? (int) $rawItem['variation_id'] : null;
                $key = "{$pid}:" . ($vid ?? 'none');

                if (!isset($mergedItems[$key])) {
                    $mergedItems[$key] = [
                        'product_id' => $pid,
                        'variation_id' => $vid,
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
            $inrSubtotal = 0.0;
            $allItemsHaveInr = !empty($mergedItems);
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

                $variation = $this->resolveLockedVariation($product, $item['variation_id']);

                if (!$this->inventoryService->reserveStock($product->id, $item['qty'], $variation?->id)) {
                    throw ValidationException::withMessages([
                        'items' => ["Insufficient stock for {$product->name}."],
                    ]);
                }

                $unitPrice = $variation ? (float) $variation->price : (float) $product->price;
                $unitInr = $variation
                    ? ($variation->price_inr !== null ? (float) $variation->price_inr : null)
                    : ($product->price_inr !== null ? (float) $product->price_inr : null);
                if ($unitInr === null) {
                    $allItemsHaveInr = false;
                } else {
                    $inrSubtotal = round($inrSubtotal + ($unitInr * $item['qty']), 2);
                }
                $sku = $variation ? ($variation->sku ?? $product->sku) : $product->sku;
                $scale = $variation ? $variation->scale : null;
                $version = $variation ? $variation->version : null;
                $lineSubtotal = round($unitPrice * $item['qty'], 2);
                $subtotal = round($subtotal + $lineSubtotal, 2);

                $orderItemsData[] = [
                    'product_id' => $product->id,
                    'variation_id' => $variation?->id,
                    'product_name' => $product->name,
                    'scale' => $scale,
                    'version' => $version,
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
            $charges = $this->calculateCharges($subtotal, $shippingMethod, $paymentMethod, $shippingPolicy);
            $shippingCharge = $charges['shipping_charge'];
            $codCharge = $charges['cod_charge'];
            $taxAmount = 0.0;
            $total = round(max(0, ($subtotal - $discountAmount) + $shippingCharge + $codCharge + $taxAmount), 2);
            $fx = $this->convertOrderTotalWithFixedInr(
                $total,
                $subtotal,
                $allItemsHaveInr ? $inrSubtotal : null,
                $data['display_currency'] ?? null
            );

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
                'display_currency' => $fx['display_currency'],
                'fx_rate' => $fx['fx_rate'],
                'display_total' => $fx['display_total'],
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
                'shipping_state_code' => $data['shipping_state_code'] ?? null,
                'shipping_pincode' => $data['shipping_pincode'],
                'shipping_country' => $shippingPolicy['country_name'],
                'shipping_country_code' => $shippingPolicy['country_iso2'],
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

            if ($paymentMethod === 'cod') {
                $this->dispatchOrderConfirmationEmail($order);
            }

            $this->notificationService->notifyAdmin(
                type: 'new_order',
                title: "New order {$order->order_number}",
                message: "{$order->shipping_name} placed a " . strtoupper($order->payment_method) . ' order for $' . number_format((float) $order->total, 2) . ' USD.',
                link: '/admin/orders',
                data: ['order_id' => $order->id, 'order_number' => $order->order_number]
            );

            if ($order->user_id) {
                $this->notificationService->notifyUser(
                    userId: (int) $order->user_id,
                    type: 'order_placed',
                    title: "Order {$order->order_number} placed",
                    message: $paymentMethod === 'cod'
                        ? "Your COD order {$order->order_number} is confirmed and queued for packing."
                        : "Your order {$order->order_number} has been created and is awaiting payment.",
                    link: "/account/orders/{$order->order_number}",
                    data: ['order_id' => $order->id, 'order_number' => $order->order_number]
                );
            }

            return $order;
        });
    }

    public function quoteOrder(array $data, ?User $user = null): array
    {
        $paymentMethod = $data['payment_method'] ?? 'cod';
        $shippingMethod = $data['shipping_method'] ?? 'standard';
        $guestEmail = $user ? null : strtolower(trim((string) ($data['email'] ?? $data['shipping_email'] ?? '')));

        $mergedItems = [];
        foreach ($data['items'] as $rawItem) {
            $pid = (int) $rawItem['product_id'];
            $vid = !empty($rawItem['variation_id']) ? (int) $rawItem['variation_id'] : null;
            $key = "{$pid}:" . ($vid ?? 'none');
            $qty = min(10, max(1, (int) ($rawItem['qty'] ?? 1)));

            if (!isset($mergedItems[$key])) {
                $mergedItems[$key] = ['product_id' => $pid, 'variation_id' => $vid, 'qty' => $qty];
            } else {
                $mergedItems[$key]['qty'] = min(10, $mergedItems[$key]['qty'] + $qty);
            }
        }

        $subtotal = 0.0;
        $inrSubtotal = 0.0;
        $allItemsHaveInr = !empty($mergedItems);
        $quotedItems = [];

        foreach ($mergedItems as $item) {
            $product = Product::with(['variations'])
                ->where('id', $item['product_id'])
                ->where('is_active', true)
                ->first();

            if (!$product) {
                throw ValidationException::withMessages([
                    'items' => ['One or more selected products are unavailable.'],
                ]);
            }

            $variation = $this->resolveLockedVariation($product, $item['variation_id'], false);
            $unitPrice = $variation ? (float) $variation->price : (float) $product->price;
            $unitInr = $variation
                ? ($variation->price_inr !== null ? (float) $variation->price_inr : null)
                : ($product->price_inr !== null ? (float) $product->price_inr : null);
            if ($unitInr === null) {
                $allItemsHaveInr = false;
            } else {
                $inrSubtotal = round($inrSubtotal + ($unitInr * $item['qty']), 2);
            }
            $availableStock = $variation ? (int) $variation->stock_qty : (int) $product->stock_qty;

            if ($availableStock < $item['qty']) {
                throw ValidationException::withMessages([
                    'items' => ["Insufficient stock for {$product->name}."],
                ]);
            }

            $lineSubtotal = round($unitPrice * $item['qty'], 2);
            $subtotal = round($subtotal + $lineSubtotal, 2);

            $quotedItems[] = [
                'product_id' => $product->id,
                'variation_id' => $variation?->id,
                'name' => $product->name,
                'has_scales' => (bool) ($product->has_scales ?? true),
                'scale' => $variation ? $variation->scale : null,
                'version' => $variation ? $variation->version : null,
                'estimated_weeks_min' => (int) ($product->estimated_weeks_min ?? 4),
                'estimated_weeks_max' => (int) ($product->estimated_weeks_max ?? 8),
                'price' => $unitPrice,
                'price_inr' => $unitInr,
                'qty' => $item['qty'],
                'subtotal' => $lineSubtotal,
                'subtotal_inr' => $unitInr !== null ? round($unitInr * $item['qty'], 2) : null,
                'stock_qty' => $availableStock,
            ];
        }

        $discountAmount = 0.0;
        $couponCode = null;
        $couponMessage = null;

        if (!empty($data['coupon_code'])) {
            $couponRes = $this->couponService->validateCoupon(
                (string) $data['coupon_code'],
                $subtotal,
                $user,
                $guestEmail ?: null
            );

            if (!$couponRes['valid']) {
                throw ValidationException::withMessages([
                    'coupon_code' => [$couponRes['message']],
                ]);
            }

            $discountAmount = (float) $couponRes['discount_amount'];
            $couponCode = $couponRes['coupon']->code;
            $couponMessage = $couponRes['message'];
        }

        $fixedInrSubtotal = $allItemsHaveInr ? $inrSubtotal : null;

        $countryProvided = trim((string) ($data['shipping_country'] ?? $data['shipping_country_code'] ?? '')) !== '';
        if (!$countryProvided) {
            $total = round(max(0, $subtotal - $discountAmount), 2);
            $fx = $this->convertOrderTotalWithFixedInr($total, $subtotal, $fixedInrSubtotal, $data['display_currency'] ?? null);
            $gw = $this->resolveGatewayPreview($total, $subtotal, $fixedInrSubtotal);

            return [
                'items' => $quotedItems,
                'subtotal' => $subtotal,
                'subtotal_inr' => $fixedInrSubtotal,
                'discount_amount' => $discountAmount,
                'coupon_code' => $couponCode,
                'coupon_message' => $couponMessage,
                'shipping_required' => true,
                'shipping_charge' => null,
                'cod_charge' => 0.0,
                'tax_amount' => 0.0,
                'total' => $total,
                'display_currency' => $fx['display_currency'],
                'fx_rate' => $fx['fx_rate'],
                'display_total' => $fx['display_total'],
                'gateway_currency' => $gw['currency'],
                'gateway_fx_rate' => $gw['fx_rate'],
                'gateway_total' => $gw['amount'],
                'free_shipping_threshold' => null,
                'shipping_method' => $shippingMethod,
                'shipping_options' => [],
                'estimated_days_min' => null,
                'estimated_days_max' => null,
                'estimated_weeks_min' => null,
                'estimated_weeks_max' => null,
                'product_estimated_weeks_min' => !empty($quotedItems) ? max(array_column($quotedItems, 'estimated_weeks_min')) : 4,
                'product_estimated_weeks_max' => !empty($quotedItems) ? max(array_column($quotedItems, 'estimated_weeks_max')) : 8,
                'cod_allowed' => null,
                'zone_name' => null,
                'shipping_country_code' => null,
            ];
        }

        $shippingPolicy = $this->shippingService->resolveForCountry(
            (string) ($data['shipping_country'] ?? ''),
            $data['shipping_country_code'] ?? null
        );

        $effectiveShippingMethod = $shippingMethod === 'express' && $shippingPolicy['express_rate_usd'] === null
            ? 'standard'
            : $shippingMethod;
        $globalCodEnabled = (bool) $this->settingService->get('cod_enabled', true);
        $codAllowed = $globalCodEnabled && (bool) $shippingPolicy['cod_allowed'];
        $effectivePaymentMethod = ($paymentMethod === 'cod' && !$codAllowed) ? 'razorpay' : $paymentMethod;

        $charges = $this->calculateCharges($subtotal, $effectiveShippingMethod, $effectivePaymentMethod, $shippingPolicy);
        $total = round(max(0, ($subtotal - $discountAmount) + $charges['shipping_charge'] + $charges['cod_charge']), 2);
        $fx = $this->convertOrderTotalWithFixedInr($total, $subtotal, $fixedInrSubtotal, $data['display_currency'] ?? null);
        $gw = $this->resolveGatewayPreview($total, $subtotal, $fixedInrSubtotal);

        $options = [
            [
                'method' => 'standard',
                'label' => 'Standard Shipping',
                'rate_usd' => ($shippingPolicy['free_shipping_threshold_usd'] !== null && $subtotal >= $shippingPolicy['free_shipping_threshold_usd'])
                    ? 0.0
                    : $shippingPolicy['standard_rate_usd'],
            ],
        ];
        if ($shippingPolicy['express_rate_usd'] !== null) {
            $options[] = [
                'method' => 'express',
                'label' => 'Express Shipping',
                'rate_usd' => $shippingPolicy['express_rate_usd'],
            ];
        }

        return [
            'items' => $quotedItems,
            'subtotal' => $subtotal,
            'subtotal_inr' => $fixedInrSubtotal,
            'discount_amount' => $discountAmount,
            'coupon_code' => $couponCode,
            'coupon_message' => $couponMessage,
            'shipping_charge' => $charges['shipping_charge'],
            'cod_charge' => $charges['cod_charge'],
            'tax_amount' => 0.0,
            'total' => $total,
            'display_currency' => $fx['display_currency'],
            'fx_rate' => $fx['fx_rate'],
            'display_total' => $fx['display_total'],
            'gateway_currency' => $gw['currency'],
            'gateway_fx_rate' => $gw['fx_rate'],
            'gateway_total' => $gw['amount'],
            'free_shipping_threshold' => $charges['free_shipping_threshold'],
            'shipping_method' => $effectiveShippingMethod,
            'shipping_options' => $options,
            'estimated_days_min' => $shippingPolicy['estimated_days_min'],
            'estimated_days_max' => $shippingPolicy['estimated_days_max'],
            'estimated_weeks_min' => $shippingPolicy['estimated_weeks_min'],
            'estimated_weeks_max' => $shippingPolicy['estimated_weeks_max'],
            'product_estimated_weeks_min' => !empty($quotedItems) ? max(array_column($quotedItems, 'estimated_weeks_min')) : 4,
            'product_estimated_weeks_max' => !empty($quotedItems) ? max(array_column($quotedItems, 'estimated_weeks_max')) : 8,
            'cod_allowed' => $codAllowed,
            'zone_name' => $shippingPolicy['zone_name'],
            'shipping_country_code' => $shippingPolicy['country_iso2'],
        ];
    }

    public function applyVerifiedPayment(
        int $orderId,
        string $paymentId,
        ?string $signature,
        int $amountPaise,
        string $currency,
        string $note
    ): array {
        return DB::transaction(function () use ($orderId, $paymentId, $signature, $amountPaise, $currency, $note) {
            /** @var Order $order */
            $order = Order::where('id', $orderId)->lockForUpdate()->firstOrFail();

            if ($order->payment_status === 'paid' && !in_array($order->status, ['cancelled', 'refunded'], true)) {
                return ['outcome' => 'already_paid', 'order' => $order];
            }

            $expected = $this->resolveExpectedGatewayCharge($order);
            if ($amountPaise !== $expected['amount_subunits'] || strtoupper($currency) !== $expected['currency']) {
                return ['outcome' => 'mismatch', 'order' => $order];
            }

            if ($order->status === 'pending' && in_array($order->payment_status, ['pending', 'failed'], true)) {
                $order->payment_status = 'paid';
                $order->status = 'confirmed';
                $order->razorpay_payment_id = $paymentId;
                if ($signature !== null) {
                    $order->razorpay_signature = $signature;
                }
                $order->confirmed_at = $order->confirmed_at ?? now();
                $order->save();

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'from_status' => 'pending',
                    'to_status' => 'confirmed',
                    'note' => $note,
                ]);

                $this->dispatchOrderConfirmationEmail($order);

                $gwDec = $this->currencyRateService->currencyDecimals($expected['currency']);
                $captureMsg = $expected['currency'] === 'USD'
                    ? 'Online payment of $' . number_format((float) $order->total, 2) . ' USD was captured.'
                    : 'Online payment of ' . $expected['currency'] . ' ' . number_format($expected['amount'], $gwDec) . ' ($' . number_format((float) $order->total, 2) . ' USD) was captured.';

                $this->notificationService->notifyAdmin(
                    type: 'payment_captured',
                    title: "Payment received for {$order->order_number}",
                    message: $captureMsg,
                    link: '/admin/orders',
                    data: ['order_id' => $order->id, 'order_number' => $order->order_number]
                );

                if ($order->user_id) {
                    $this->notificationService->notifyUser(
                        userId: (int) $order->user_id,
                        type: 'payment_confirmed',
                        title: "Payment confirmed for {$order->order_number}",
                        message: "We received your payment for order {$order->order_number}. Preparation is underway.",
                        link: "/account/orders/{$order->order_number}",
                        data: ['order_id' => $order->id, 'order_number' => $order->order_number]
                    );
                }

                return ['outcome' => 'confirmed', 'order' => $order];
            }

            if ($order->payment_status === 'refunded') {
                $this->auditService->log(
                    action: 'payment.replay_rejected',
                    actorType: 'system',
                    targetType: 'order',
                    targetId: $order->id,
                    metadata: [
                        'order_number' => $order->order_number,
                        'status' => $order->status,
                        'payment_status' => $order->payment_status,
                        'payment_id' => $paymentId,
                    ]
                );

                return ['outcome' => 'invalid_state', 'order' => $order];
            }

            // Order cannot accept capture (e.g. cancelled/expired with pending or failed payment,
            // or non-pending unpaid state): always record gateway payment ID and refund or flag it.
            $paymentData = is_array($order->payment_data) ? $order->payment_data : [];
            $paymentData['late_payment_id'] = $paymentId;

            $order->razorpay_payment_id = $paymentId;
            if ($signature !== null) {
                $order->razorpay_signature = $signature;
            }

            $refundId = $this->paymentService->refundPayment(
                $paymentId,
                $expected['amount'],
                $expected['currency'],
                $expected['amount_subunits']
            );

            if ($refundId) {
                $order->payment_status = 'refunded';
                $order->refund_id = $refundId;
                $order->refunded_at = now();
                $paymentData['needs_refund'] = false;
                unset($paymentData['refund_failure_reason']);
                $order->payment_data = $paymentData;
                $order->save();

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'from_status' => $order->status,
                    'to_status' => $order->status,
                    'note' => "Captured payment {$paymentId} could not be applied to {$order->status} order and was automatically refunded ({$refundId}).",
                ]);

                $this->auditService->log(
                    action: 'order.late_payment_refunded',
                    actorType: 'system',
                    targetType: 'order',
                    targetId: $order->id,
                    metadata: ['order_number' => $order->order_number, 'payment_id' => $paymentId, 'refund_id' => $refundId]
                );

                return ['outcome' => 'late_payment_refunded', 'order' => $order];
            }

            $paymentData['needs_refund'] = true;
            $paymentData['refund_failure_reason'] = 'Automatic refund of unaccepted payment failed; manual refund required.';
            $order->payment_data = $paymentData;
            $order->save();

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'from_status' => $order->status,
                'to_status' => $order->status,
                'note' => "Captured payment {$paymentId} could not be applied to {$order->status} order; automatic refund failed — manual refund retry flagged.",
            ]);

            $this->auditService->log(
                action: 'order.late_payment_needs_refund',
                actorType: 'system',
                targetType: 'order',
                targetId: $order->id,
                metadata: ['order_number' => $order->order_number, 'payment_id' => $paymentId]
            );

            $this->notificationService->notifyAdmin(
                type: 'refund_required',
                title: "Manual refund required: {$order->order_number}",
                message: "A late payment ({$paymentId}) arrived on {$order->status} order {$order->order_number} and automatic refund failed.",
                link: '/admin/orders',
                data: ['order_id' => $order->id, 'order_number' => $order->order_number]
            );

            return ['outcome' => 'late_payment_needs_refund', 'order' => $order];
        });
    }

    public function cancelOrder(
        Order $order,
        ?User $user = null,
        ?string $reason = null,
        ?AdminUser $admin = null,
        bool $allowProcessing = false
    ): bool {
        return DB::transaction(function () use ($order, $user, $reason, $admin, $allowProcessing) {
            $locked = Order::with('items')
                ->where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                return false;
            }

            $cancellable = $allowProcessing
                ? in_array($locked->status, ['pending', 'confirmed', 'processing'], true)
                : $locked->isCancellable();

            if (!$cancellable) {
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
                $expectedRefund = $this->resolveExpectedGatewayCharge($locked);
                $refundId = $this->paymentService->refundPayment(
                    $locked->razorpay_payment_id,
                    $expectedRefund['amount'],
                    $expectedRefund['currency'],
                    $expectedRefund['amount_subunits']
                );
                $paymentData = is_array($locked->payment_data) ? $locked->payment_data : [];

                if ($refundId) {
                    $locked->payment_status = 'refunded';
                    $locked->refund_id = $refundId;
                    $locked->refunded_at = now();
                    $paymentData['needs_refund'] = false;
                    unset($paymentData['refund_failure_reason']);
                    $locked->payment_data = $paymentData;
                    $locked->save();

                    $this->auditService->log(
                        action: 'order.refunded',
                        actorType: $admin ? 'admin' : ($user ? 'user' : 'system'),
                        actorId: $admin?->id ?? $user?->id,
                        actorEmail: $admin?->email ?? $user?->email,
                        targetType: 'order',
                        targetId: $locked->id,
                        metadata: ['order_number' => $locked->order_number, 'refund_id' => $refundId]
                    );
                } else {
                    $paymentData['needs_refund'] = true;
                    $paymentData['refund_failure_reason'] = 'Gateway refund call failed during cancellation.';
                    $locked->payment_data = $paymentData;
                    $locked->save();

                    $this->auditService->log(
                        action: 'order.refund_failed',
                        actorType: $admin ? 'admin' : ($user ? 'user' : 'system'),
                        actorId: $admin?->id ?? $user?->id,
                        actorEmail: $admin?->email ?? $user?->email,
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
                'admin_user_id' => $admin?->id,
            ]);

            if ($admin === null) {
                $this->notificationService->notifyAdmin(
                    type: 'order_cancelled',
                    title: "Order cancelled: {$locked->order_number}",
                    message: "{$locked->shipping_name} cancelled order {$locked->order_number}.",
                    link: '/admin/orders',
                    data: ['order_id' => $locked->id, 'order_number' => $locked->order_number]
                );
            }
            if ($locked->user_id) {
                $this->notificationService->notifyUser(
                    userId: (int) $locked->user_id,
                    type: 'order_status_updated',
                    title: "Order {$locked->order_number} cancelled",
                    message: $reason ?: "Order {$locked->order_number} has been cancelled.",
                    link: "/account/orders/{$locked->order_number}",
                    data: ['order_id' => $locked->id, 'order_number' => $locked->order_number, 'status' => 'cancelled']
                );
            }

            $this->dispatchOrderStatusEmail(
                $locked,
                'Order Cancelled',
                $reason ?: 'Your order has been cancelled.',
                $fromStatus
            );

            return true;
        });
    }

    public function adminTransitionStatus(
        Order $order,
        string $toStatus,
        AdminUser $admin,
        ?string $note = null,
        ?Request $request = null
    ): Order {
        if ($toStatus === 'refunded') {
            throw ValidationException::withMessages([
                'status' => ['Refund status cannot be set manually without a confirmed gateway refund. Cancel the order or use Retry Refund.'],
            ]);
        }

        return DB::transaction(function () use ($order, $toStatus, $admin, $note, $request) {
            /** @var Order $locked */
            $locked = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();
            $fromStatus = $locked->status;

            if (
                $locked->payment_method === 'razorpay'
                && in_array($locked->payment_status, ['pending', 'failed'], true)
                && $toStatus !== 'cancelled'
            ) {
                throw ValidationException::withMessages([
                    'status' => ['Unpaid online orders can only be cancelled until payment is captured.'],
                ]);
            }

            $allowed = self::ALLOWED_ADMIN_TRANSITIONS[$fromStatus] ?? [];
            if (!in_array($toStatus, $allowed, true)) {
                throw ValidationException::withMessages([
                    'status' => ["Transition from '{$fromStatus}' to '{$toStatus}' is not allowed."],
                ]);
            }

            if ($toStatus === 'cancelled') {
                $cancelled = $this->cancelOrder(
                    $locked,
                    null,
                    $note ?: 'Cancelled by administrator.',
                    $admin,
                    true
                );

                if (!$cancelled) {
                    throw ValidationException::withMessages([
                        'status' => ["Order cannot be cancelled from status '{$fromStatus}'."],
                    ]);
                }

                $this->auditService->log(
                    action: 'order.status.cancelled',
                    actorType: 'admin',
                    actorId: $admin->id,
                    actorEmail: $admin->email,
                    targetType: 'order',
                    targetId: $locked->id,
                    metadata: ['from' => $fromStatus, 'to' => 'cancelled'],
                    request: $request
                );

                return $locked->fresh(['items', 'statusHistories', 'user:id,name,email']);
            }

            $locked->status = $toStatus;
            if ($toStatus === 'shipped' && !$locked->shipped_at) {
                $locked->shipped_at = now();
            }
            if ($toStatus === 'delivered' && !$locked->delivered_at) {
                $locked->delivered_at = now();
            }
            if ($toStatus === 'confirmed' && !$locked->confirmed_at) {
                $locked->confirmed_at = now();
            }
            $locked->save();

            OrderStatusHistory::create([
                'order_id' => $locked->id,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'note' => $note ?: 'Status updated by administrator.',
                'admin_user_id' => $admin->id,
            ]);

            $this->auditService->log(
                action: 'order.status.updated',
                actorType: 'admin',
                actorId: $admin->id,
                actorEmail: $admin->email,
                targetType: 'order',
                targetId: $locked->id,
                metadata: ['from' => $fromStatus, 'to' => $toStatus],
                request: $request
            );

            if ($locked->user_id) {
                $this->notificationService->notifyUser(
                    userId: (int) $locked->user_id,
                    type: 'order_status_updated',
                    title: "Order {$locked->order_number}: " . ucfirst($toStatus),
                    message: $note ?: "Your order {$locked->order_number} status updated from {$fromStatus} to {$toStatus}.",
                    link: "/account/orders/{$locked->order_number}",
                    data: ['order_id' => $locked->id, 'order_number' => $locked->order_number, 'status' => $toStatus]
                );
            }

            $this->dispatchOrderStatusEmail(
                $locked,
                'Order Status Updated — ' . ucfirst($toStatus),
                $note ?: "Your order status has been updated to " . ucfirst($toStatus) . '.',
                $fromStatus
            );

            return $locked->fresh(['items', 'statusHistories', 'user:id,name,email']);
        });
    }

    public function retryRefund(Order $order, AdminUser $admin, ?Request $request = null): Order
    {
        return DB::transaction(function () use ($order, $admin, $request) {
            /** @var Order $locked */
            $locked = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_status === 'refunded') {
                throw ValidationException::withMessages([
                    'refund' => ['This order has already been refunded.'],
                ]);
            }

            $paymentId = $locked->razorpay_payment_id ?: ($locked->payment_data['late_payment_id'] ?? null);
            $needsRefund = !empty($locked->payment_data['needs_refund']);

            if (!$paymentId || (!$needsRefund && $locked->status !== 'cancelled')) {
                throw ValidationException::withMessages([
                    'refund' => ['Refund retry is only permitted for cancelled orders or orders flagged for refund recovery.'],
                ]);
            }

            $expectedRefund = $this->resolveExpectedGatewayCharge($locked);
            $refundId = $this->paymentService->refundPayment(
                $paymentId,
                $expectedRefund['amount'],
                $expectedRefund['currency'],
                $expectedRefund['amount_subunits']
            );
            if (!$refundId) {
                $paymentData = is_array($locked->payment_data) ? $locked->payment_data : [];
                $paymentData['needs_refund'] = true;
                $paymentData['refund_failure_reason'] = 'Manual refund retry failed at payment gateway.';
                $locked->payment_data = $paymentData;
                $locked->save();

                $this->auditService->log(
                    action: 'order.refund_retry_failed',
                    actorType: 'admin',
                    actorId: $admin->id,
                    actorEmail: $admin->email,
                    targetType: 'order',
                    targetId: $locked->id,
                    metadata: ['order_number' => $locked->order_number, 'payment_id' => $paymentId],
                    request: $request
                );

                throw ValidationException::withMessages([
                    'refund' => ['Razorpay refund call failed. Please verify gateway status or try again.'],
                ]);
            }

            $paymentData = is_array($locked->payment_data) ? $locked->payment_data : [];
            $paymentData['needs_refund'] = false;
            unset($paymentData['refund_failure_reason']);

            $locked->payment_status = 'refunded';
            $locked->refund_id = $refundId;
            $locked->refunded_at = now();
            $locked->payment_data = $paymentData;
            $locked->save();

            OrderStatusHistory::create([
                'order_id' => $locked->id,
                'from_status' => $locked->status,
                'to_status' => $locked->status,
                'note' => "Refund completed via administrator retry ({$refundId}).",
                'admin_user_id' => $admin->id,
            ]);

            $this->auditService->log(
                action: 'order.refund_retried',
                actorType: 'admin',
                actorId: $admin->id,
                actorEmail: $admin->email,
                targetType: 'order',
                targetId: $locked->id,
                metadata: ['order_number' => $locked->order_number, 'refund_id' => $refundId],
                request: $request
            );

            $this->dispatchOrderStatusEmail(
                $locked,
                'Order Refund Processed',
                "Your refund ({$refundId}) has been processed.",
                $locked->status
            );

            return $locked->fresh(['items', 'statusHistories', 'user:id,name,email']);
        });
    }

    protected function resolveLockedVariation(Product $product, ?int $variationId, bool $lock = true): ?ProductVariation
    {
        $variationCount = $product->variations()->count();

        if ($variationCount > 0) {
            if ($variationId === null) {
                if ($variationCount === 1 && !($product->has_scales ?? true)) {
                    $singleQuery = $product->variations();
                    if ($lock) {
                        $singleQuery->lockForUpdate();
                    }
                    return $singleQuery->first();
                }

                throw ValidationException::withMessages([
                    'items' => ["Please select a scale variation for {$product->name}."],
                ]);
            }

            $query = $product->variations()->where('id', $variationId);
            if ($lock) {
                $query->lockForUpdate();
            }
            $variation = $query->first();

            if (!$variation) {
                throw ValidationException::withMessages([
                    'items' => ['Selected product variation does not belong to this product.'],
                ]);
            }

            return $variation;
        }

        if ($variationId !== null) {
            throw ValidationException::withMessages([
                'items' => ['Selected product variation does not belong to this product.'],
            ]);
        }

        return null;
    }

    protected function calculateCharges(
        float $subtotal,
        string $shippingMethod,
        string $paymentMethod,
        array $shippingPolicy
    ): array {
        $freeShippingThreshold = $shippingPolicy['free_shipping_threshold_usd'];
        $standardShippingFee = (float) $shippingPolicy['standard_rate_usd'];
        $expressShippingFee = $shippingPolicy['express_rate_usd'] !== null ? (float) $shippingPolicy['express_rate_usd'] : $standardShippingFee;
        $codChargeFee = (float) $this->settingService->get('cod_charge', 2.0);

        $isFreeStandard = $freeShippingThreshold !== null && $subtotal >= (float) $freeShippingThreshold;
        $shippingCharge = $shippingMethod === 'express'
            ? $expressShippingFee
            : ($isFreeStandard ? 0.0 : $standardShippingFee);

        $codCharge = $paymentMethod === 'cod' ? $codChargeFee : 0.0;

        return [
            'shipping_charge' => round((float) $shippingCharge, 2),
            'cod_charge' => round((float) $codCharge, 2),
            'free_shipping_threshold' => $freeShippingThreshold !== null ? (float) $freeShippingThreshold : null,
        ];
    }

    public function attachTracking(
        Order $order,
        array $trackingData,
        AdminUser $admin,
        ?Request $request = null
    ): Order {
        return DB::transaction(function () use ($order, $trackingData, $admin, $request) {
            /** @var Order $locked */
            $locked = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, ['cancelled', 'refunded'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot attach tracking details to a cancelled or refunded order.'],
                ]);
            }

            if ($locked->payment_method === 'razorpay' && $locked->payment_status !== 'paid') {
                throw ValidationException::withMessages([
                    'status' => ['Cannot ship or attach tracking to an unpaid online order.'],
                ]);
            }

            $fromStatus = $locked->status;
            $nextStatus = in_array($fromStatus, ['confirmed', 'processing'], true) ? 'shipped' : $fromStatus;

            if ($nextStatus !== $fromStatus) {
                $allowed = self::ALLOWED_ADMIN_TRANSITIONS[$fromStatus] ?? [];
                if (!in_array($nextStatus, $allowed, true)) {
                    throw ValidationException::withMessages([
                        'status' => ["Transition from '{$fromStatus}' to '{$nextStatus}' is not allowed."],
                    ]);
                }
            }

            $locked->update([
                'shipping_carrier' => $trackingData['shipping_carrier'],
                'tracking_number' => $trackingData['tracking_number'],
                'tracking_url' => $trackingData['tracking_url'] ?? null,
                'status' => $nextStatus,
                'shipped_at' => $locked->shipped_at ?? now(),
            ]);

            if ($fromStatus !== $nextStatus) {
                OrderStatusHistory::create([
                    'order_id' => $locked->id,
                    'from_status' => $fromStatus,
                    'to_status' => $nextStatus,
                    'note' => 'Tracking added: ' . $trackingData['shipping_carrier'] . ' #' . $trackingData['tracking_number'],
                    'admin_user_id' => $admin->id,
                ]);
            }

            $this->auditService->log(
                action: 'order.tracking.updated',
                actorType: 'admin',
                actorId: $admin->id,
                actorEmail: $admin->email,
                targetType: 'order',
                targetId: $locked->id,
                metadata: [
                    'from' => $fromStatus,
                    'to' => $nextStatus,
                    'carrier' => $trackingData['shipping_carrier'],
                    'tracking_number' => $trackingData['tracking_number'],
                ],
                request: $request
            );

            if ($locked->user_id) {
                $this->notificationService->notifyUser(
                    userId: (int) $locked->user_id,
                    type: 'order_shipped',
                    title: "Tracking updated for {$locked->order_number}",
                    message: "{$trackingData['shipping_carrier']} tracking #{$trackingData['tracking_number']} is now available.",
                    link: "/account/orders/{$locked->order_number}",
                    data: [
                        'order_id' => $locked->id,
                        'order_number' => $locked->order_number,
                        'tracking_number' => $trackingData['tracking_number'],
                    ]
                );
            }

            $this->dispatchOrderStatusEmail(
                $locked,
                'Shipping & Courier Details Updated',
                "Courier: {$trackingData['shipping_carrier']} · Tracking #: {$trackingData['tracking_number']}",
                $fromStatus !== $nextStatus ? $fromStatus : null,
                true
            );

            return $locked->fresh(['items', 'statusHistories', 'user:id,name,email']);
        });
    }

    protected function dispatchOrderConfirmationEmail(Order $order): void
    {
        $order->loadMissing(['user:id,email', 'items']);
        $recipient = $order->user?->email ?? $order->guest_email;
        if (!is_string($recipient) || trim($recipient) === '') {
            return;
        }

        $email = trim($recipient);
        $orderId = $order->id;

        DB::afterCommit(function () use ($orderId, $email) {
            try {
                $freshOrder = Order::with(['items'])->find($orderId);
                if ($freshOrder) {
                    $this->queueOrderMail($email, new OrderConfirmationMail($freshOrder));
                }
            } catch (\Throwable $e) {
                Log::warning('Order confirmation mail dispatch failed: ' . $e->getMessage(), [
                    'order_id' => $orderId,
                ]);
            }
        });
    }

    protected function dispatchOrderStatusEmail(
        Order $order,
        string $headline,
        ?string $statusNote = null,
        ?string $previousStatus = null,
        bool $trackingUpdated = false
    ): void {
        $order->loadMissing(['user:id,email', 'items']);
        $recipient = $order->user?->email ?? $order->guest_email;
        if (!is_string($recipient) || trim($recipient) === '') {
            return;
        }

        $email = trim($recipient);
        $orderId = $order->id;

        DB::afterCommit(function () use ($orderId, $email, $headline, $statusNote, $previousStatus, $trackingUpdated) {
            try {
                $freshOrder = Order::with(['items'])->find($orderId);
                if ($freshOrder) {
                    $this->queueOrderMail(
                        $email,
                        new OrderStatusUpdatedMail($freshOrder, $headline, $statusNote, $previousStatus, $trackingUpdated)
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('Order status update mail dispatch failed: ' . $e->getMessage(), [
                    'order_id' => $orderId,
                ]);
            }
        });
    }

    protected function queueOrderMail(string $email, \Illuminate\Mail\Mailable $mailable): void
    {
        $hasOrdersSmtp = filled(config('mail.mailers.orders_smtp.username'))
            && filled(config('mail.mailers.orders_smtp.password'))
            && !in_array(config('mail.default'), ['array', 'log'], true);

        if ($hasOrdersSmtp) {
            Mail::mailer('orders_smtp')->to($email)->queue($mailable);
            return;
        }

        Mail::to($email)->queue($mailable);
    }

    public function expireUnpaidOrders(): int
    {
        $expiredIds = Order::where('status', 'pending')
            ->whereIn('payment_status', ['pending', 'failed'])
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
                    || !in_array($locked->payment_status, ['pending', 'failed'], true)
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

    /**
     * Prepare and snapshot the exact gateway currency charge on an online order at checkout.
     *
     * @return array{currency: string, fx_rate: float, amount: float, amount_subunits: int}
     */
    public function prepareRazorpayCharge(Order $order): array
    {
        $gwCurrency = strtoupper(trim($this->paymentService->getCurrency() ?: 'INR'));
        $usdTotal = round((float) $order->total, 2);

        if ($gwCurrency === 'USD') {
            $rate = 1.0;
            $amount = $usdTotal;
        } elseif (
            strtoupper((string) $order->display_currency) === $gwCurrency
            && $order->display_total !== null
            && (float) $order->fx_rate > 0
        ) {
            $rate = (float) $order->fx_rate;
            $amount = (float) $order->display_total;
        } else {
            $rate = $this->currencyRateService->getRateForCurrency($gwCurrency);
            if ($rate === null) {
                $this->currencyRateService->refreshRates();
                $rate = $this->currencyRateService->getRateForCurrency($gwCurrency);
            }
            if ($rate === null) {
                throw new \RuntimeException("Exchange rate unavailable for payment gateway currency {$gwCurrency}.");
            }
            $decimals = $this->currencyRateService->currencyDecimals($gwCurrency);
            $amount = round($usdTotal * $rate, $decimals);
        }

        $subunits = $this->currencyRateService->toSubunits($amount, $gwCurrency);
        $paymentData = is_array($order->payment_data) ? $order->payment_data : [];
        $paymentData['gateway_currency'] = $gwCurrency;
        $paymentData['gateway_fx_rate'] = $rate;
        $paymentData['gateway_amount'] = $amount;
        $paymentData['gateway_amount_subunits'] = $subunits;
        $order->payment_data = $paymentData;

        return [
            'currency' => $gwCurrency,
            'fx_rate' => $rate,
            'amount' => $amount,
            'amount_subunits' => $subunits,
        ];
    }

    /**
     * Resolve expected payment amount/currency for verification, webhooks, and refunds.
     *
     * @return array{currency: string, fx_rate: float, amount: float, amount_subunits: int}
     */
    public function resolveExpectedGatewayCharge(Order $order): array
    {
        $paymentData = is_array($order->payment_data) ? $order->payment_data : [];
        if (isset($paymentData['gateway_amount_subunits']) && !empty($paymentData['gateway_currency'])) {
            $currency = strtoupper((string) $paymentData['gateway_currency']);
            $decimals = $this->currencyRateService->currencyDecimals($currency);
            $subunits = (int) $paymentData['gateway_amount_subunits'];
            $amount = isset($paymentData['gateway_amount'])
                ? (float) $paymentData['gateway_amount']
                : round($subunits / (10 ** $decimals), $decimals);

            return [
                'currency' => $currency,
                'fx_rate' => isset($paymentData['gateway_fx_rate']) ? (float) $paymentData['gateway_fx_rate'] : 1.0,
                'amount' => $amount,
                'amount_subunits' => $subunits,
            ];
        }

        $gwCurrency = strtoupper(trim($this->paymentService->getCurrency() ?: 'INR'));
        $usdTotal = round((float) $order->total, 2);

        if ($gwCurrency === 'USD') {
            return [
                'currency' => 'USD',
                'fx_rate' => 1.0,
                'amount' => $usdTotal,
                'amount_subunits' => $this->currencyRateService->toSubunits($usdTotal, 'USD'),
            ];
        }

        if (
            strtoupper((string) $order->display_currency) === $gwCurrency
            && $order->display_total !== null
            && (float) $order->fx_rate > 0
        ) {
            $amount = (float) $order->display_total;
            return [
                'currency' => $gwCurrency,
                'fx_rate' => (float) $order->fx_rate,
                'amount' => $amount,
                'amount_subunits' => $this->currencyRateService->toSubunits($amount, $gwCurrency),
            ];
        }

        return [
            'currency' => $gwCurrency,
            'fx_rate' => 1.0,
            'amount' => $usdTotal,
            'amount_subunits' => $this->currencyRateService->toSubunits($usdTotal, $gwCurrency),
        ];
    }

    /**
     * Anchor INR conversion to fixed product price_inr totals when every line item carries price_inr,
     * eliminating USD round-trip paise drift (e.g. 24000 becoming 24000.03).
     *
     * @return array{display_currency: string, fx_rate: float, display_total: float}
     */
    protected function convertOrderTotalWithFixedInr(
        float $usdTotal,
        float $usdSubtotal,
        ?float $fixedInrSubtotal,
        ?string $requestedCurrency
    ): array {
        $converted = $this->currencyRateService->convertUsdAmount($usdTotal, $requestedCurrency);
        if ($converted['display_currency'] === 'INR' && $fixedInrSubtotal !== null && (float) $converted['fx_rate'] > 0) {
            $nonItemDeltaUsd = $usdTotal - $usdSubtotal;
            $converted['display_total'] = round(max(0.0, $fixedInrSubtotal + ($nonItemDeltaUsd * (float) $converted['fx_rate'])), 2);
        }

        return $converted;
    }

    /**
     * @return array{currency: string, fx_rate: float|null, amount: float|null}
     */
    protected function resolveGatewayPreview(float $usdTotal, float $usdSubtotal = 0.0, ?float $fixedInrSubtotal = null): array
    {
        $gwCurrency = strtoupper(trim($this->paymentService->getCurrency() ?: 'INR'));
        if ($gwCurrency === 'USD') {
            return [
                'currency' => 'USD',
                'fx_rate' => 1.0,
                'amount' => round($usdTotal, 2),
            ];
        }

        $rate = $this->currencyRateService->getRateForCurrency($gwCurrency);
        if ($rate === null || $rate <= 0) {
            return [
                'currency' => $gwCurrency,
                'fx_rate' => null,
                'amount' => null,
            ];
        }

        $decimals = $this->currencyRateService->currencyDecimals($gwCurrency);
        if ($gwCurrency === 'INR' && $fixedInrSubtotal !== null) {
            $nonItemDeltaUsd = $usdTotal - $usdSubtotal;
            $amount = round(max(0.0, $fixedInrSubtotal + ($nonItemDeltaUsd * $rate)), $decimals);
        } else {
            $amount = round($usdTotal * $rate, $decimals);
        }

        return [
            'currency' => $gwCurrency,
            'fx_rate' => $rate,
            'amount' => $amount,
        ];
    }
}
