<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

class CollectionProduct extends Pivot
{
    protected $table = 'collection_product';

    public $incrementing = true;

    protected $fillable = [
        'collection_id',
        'product_id',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'collection_id' => 'integer',
            'product_id' => 'integer',
            'position' => 'integer',
        ];
    }
}
