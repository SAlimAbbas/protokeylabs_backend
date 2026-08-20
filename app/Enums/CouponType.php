<?php

namespace App\Enums;

enum CouponType: string
{
    case PERCENT = 'percent';
    case FIXED = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::PERCENT => 'Percentage Discount (%)',
            self::FIXED => 'Fixed Amount Discount ($)',
        };
    }
}
