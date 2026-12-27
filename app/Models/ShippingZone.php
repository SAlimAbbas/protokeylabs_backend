<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShippingZone extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'standard_rate_usd',
        'express_rate_usd',
        'free_shipping_threshold_usd',
        'estimated_days_min',
        'estimated_days_max',
        'estimated_weeks_min',
        'estimated_weeks_max',
        'cod_allowed',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'standard_rate_usd' => 'decimal:2',
            'express_rate_usd' => 'decimal:2',
            'free_shipping_threshold_usd' => 'decimal:2',
            'estimated_days_min' => 'integer',
            'estimated_days_max' => 'integer',
            'estimated_weeks_min' => 'integer',
            'estimated_weeks_max' => 'integer',
            'cod_allowed' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function countries(): HasMany
    {
        return $this->hasMany(ShippingZoneCountry::class, 'zone_id')->orderBy('country_name');
    }
}
