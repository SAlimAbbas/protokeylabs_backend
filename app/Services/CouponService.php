<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;

class CouponService
{
    public function validateCoupon(string $code, float $subtotal, ?User $user = null, ?string $guestEmail = null): array
    {
        $coupon = Coupon::where('code', strtoupper(trim($code)))->first();

        if (!$coupon || !$coupon->isValid()) {
            return ['valid' => false, 'message' => 'This coupon is invalid, expired, or reached its usage limit.'];
        }

        if ($coupon->min_order_value && $subtotal < $coupon->min_order_value) {
            return [
                'valid' => false,
                'message' => "Order subtotal must be at least {$coupon->min_order_value} to use this coupon.",
            ];
        }

        if ($coupon->usage_limit_per_user) {
            if ($user) {
                $userOrdersCount = Order::where('user_id', $user->id)
                    ->where('coupon_id', $coupon->id)
                    ->whereNotIn('status', ['cancelled', 'refunded'])
                    ->count();

                if ($userOrdersCount >= $coupon->usage_limit_per_user) {
                    return ['valid' => false, 'message' => 'You have already utilized this promotional code.'];
                }
            } elseif ($guestEmail) {
                $normalizedEmail = strtolower(trim($guestEmail));
                $guestOrdersCount = Order::whereRaw('LOWER(guest_email) = ?', [$normalizedEmail])
                    ->where('coupon_id', $coupon->id)
                    ->whereNotIn('status', ['cancelled', 'refunded'])
                    ->count();

                if ($guestOrdersCount >= $coupon->usage_limit_per_user) {
                    return ['valid' => false, 'message' => 'This email has already utilized this promotional code.'];
                }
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
