<?php

namespace App\Models;

use App\Models\Concerns\ReleasesUniqueOnSoftDelete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Collection extends Model
{
    use SoftDeletes, ReleasesUniqueOnSoftDelete;

    protected array $softDeleteUniqueColumns = [
        'slug' => 140,
    ];

    public const TYPES = ['manual', 'series', 'category', 'tag', 'rule'];

    public const RULES = ['new_arrivals', 'sale', 'featured', 'bestsellers'];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'cover_image',
        'type',
        'rule',
        'source_id',
        'product_limit',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'product_limit' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Collection $collection) {
            if (empty($collection->slug)) {
                $collection->slug = Str::slug($collection->name);
            }
        });
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'collection_product', 'collection_id', 'product_id')
            ->using(CollectionProduct::class)
            ->withPivot('position')
            ->withTimestamps()
            ->orderBy('collection_product.position');
    }

    public function homeSections(): HasMany
    {
        return $this->hasMany(HomeSection::class);
    }
}
