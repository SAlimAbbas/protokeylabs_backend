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
        'height_cm',
        'price',
        'compare_price',
        'sku',
        'stock_qty',
        'is_default',
        'sort_order',
    ];

    protected $casts = [
        'height_cm' => 'float',
        'price' => 'float',
        'compare_price' => 'float',
        'stock_qty' => 'integer',
        'is_default' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
