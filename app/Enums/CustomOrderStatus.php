<?php

namespace App\Enums;

enum CustomOrderStatus: string
{
    case NEW = 'new';
    case REVIEWING = 'reviewing';
    case QUOTED = 'quoted';
    case ACCEPTED = 'accepted';
    case IN_PRODUCTION = 'in_production';
    case SHIPPED = 'shipped';
    case REJECTED = 'rejected';
    case COMPLETED = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::NEW => 'New Request',
            self::REVIEWING => 'Reviewing Geometry',
            self::QUOTED => 'Quote Provided',
            self::ACCEPTED => 'Accepted by Customer',
            self::IN_PRODUCTION => 'In 3D Sculpt & Production',
            self::SHIPPED => 'Dispatched / Shipped',
            self::REJECTED => 'Declined',
            self::COMPLETED => 'Completed',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::NEW => 'warning',
            self::REVIEWING => 'info',
            self::QUOTED => 'primary',
            self::ACCEPTED => 'success',
            self::IN_PRODUCTION => 'info',
            self::SHIPPED => 'primary',
            self::REJECTED => 'danger',
            self::COMPLETED => 'success',
        };
    }
}
