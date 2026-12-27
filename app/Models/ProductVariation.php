<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductVariation extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'scale',
        'scale_label',
        'version',
        'version_extra_inr',
        'height_cm',
        'price',
        'compare_price',
        'price_inr',
        'compare_price_inr',
        'sku',
        'stock_qty',
        'is_default',
        'sort_order',
        'image_urls',
    ];

    protected $casts = [
        'version_extra_inr' => 'float',
        'height_cm' => 'float',
        'price' => 'float',
        'compare_price' => 'float',
        'price_inr' => 'float',
        'compare_price_inr' => 'float',
        'stock_qty' => 'integer',
        'is_default' => 'boolean',
        'sort_order' => 'integer',
        'image_urls' => 'array',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
