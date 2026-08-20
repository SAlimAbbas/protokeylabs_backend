<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case RAZORPAY = 'razorpay';
    case COD = 'cod';
    case FREE = 'free';

    public function label(): string
    {
        return match ($this) {
            self::RAZORPAY => 'Razorpay (Cards / UPI / NetBanking)',
            self::COD => 'Cash on Delivery',
            self::FREE => 'Complimentary',
        };
    }
}
