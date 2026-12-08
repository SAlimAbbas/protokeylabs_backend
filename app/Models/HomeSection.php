<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HomeSection extends Model
{
    public const TYPES = [
        'banner_hero',
        'series_strip',
        'statement',
        'collection_tiles',
        'product_grid',
        'product_carousel',
        'promo_tiles',
        'wide_banner',
        'testimonials',
        'faq',
        'usp_strip',
        'commission_cta',
        'workshop_gallery',
    ];

    protected $fillable = [
        'type',
        'title',
        'subtitle',
        'collection_id',
        'config',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'collection_id' => 'integer',
            'config' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }
}
