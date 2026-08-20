<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;

class CouponService
{
    public function validateCoupon(string $code, float $subtotal, ?User $user = null): array
    {
        $coupon = Coupon::where('code', strtoupper(trim($code)))->first();

        if (!$coupon) {
            return ['valid' => false, 'message' => 'Coupon code not recognized.'];
        }

        if (!$coupon->isValid()) {
            return ['valid' => false, 'message' => 'This coupon has expired or reached maximum usage limit.'];
        }

        if ($coupon->min_order_value && $subtotal < $coupon->min_order_value) {
            return [
                'valid' => false,
                'message' => "Order subtotal must be at least \${$coupon->min_order_value} to use this coupon.",
            ];
        }

        if ($user && $coupon->usage_limit_per_user) {
            $userOrdersCount = Order::where('user_id', $user->id)
                ->where('coupon_id', $coupon->id)
                ->whereNotIn('status', ['cancelled', 'refunded'])
                ->count();

            if ($userOrdersCount >= $coupon->usage_limit_per_user) {
                return ['valid' => false, 'message' => 'You have already utilized this promotional code.'];
            }
        }

        $discount = $coupon->calculateDiscount($subtotal);

        return [
            'valid' => true,
            'coupon' => $coupon,
            'discount_amount' => $discount,
            'message' => 'Coupon applied successfully!',
        ];
    }
}
