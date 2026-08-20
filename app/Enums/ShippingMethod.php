<?php

namespace App\Enums;

enum ShippingMethod: string
{
    case STANDARD = 'standard';
    case EXPRESS = 'express';

    public function label(): string
    {
        return match ($this) {
            self::STANDARD => 'Standard Tracked Air (7–21 Days)',
            self::EXPRESS => 'Express Priority Courier (3–7 Days)',
        };
    }
}
