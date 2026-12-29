<?php

namespace App\Models;

use App\Models\Concerns\ReleasesUniqueOnSoftDelete;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory, SoftDeletes, ReleasesUniqueOnSoftDelete;

    protected array $softDeleteUniqueColumns = [
        'slug' => 255,
        'sku' => 100,
    ];

    protected $fillable = [
        'name',
        'slug',
        'short_description',
        'description',
        'materials_and_finish',
        'series_id',
        'category_id',
        'brand_id',
        'price',
        'compare_price',
        'price_inr',
        'compare_price_inr',
        'sku',
        'weight_kg',
        'height_cm',
        'material',
        'has_scales',
        'custom_fields',
        'stock_qty',
        'estimated_weeks_min',
        'estimated_weeks_max',
        'low_stock_threshold',
        'is_active',
        'is_featured',
        'is_new_arrival',
        'sort_order',
        'view_count',
        'meta_title',
        'meta_description',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'compare_price' => 'decimal:2',
            'price_inr' => 'decimal:2',
            'compare_price_inr' => 'decimal:2',
            'weight_kg' => 'decimal:3',
            'height_cm' => 'decimal:1',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'is_new_arrival' => 'boolean',
            'has_scales' => 'boolean',
            'custom_fields' => 'array',
            'stock_qty' => 'integer',
            'estimated_weeks_min' => 'integer',
            'estimated_weeks_max' => 'integer',
            'low_stock_threshold' => 'integer',
            'sort_order' => 'integer',
            'view_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Product $product) {
            if (empty($product->slug)) {
                $base = Str::slug($product->name) ?: 'figure';
                $candidate = $base;
                $suffix = 2;
                while (static::withTrashed()->where('slug', $candidate)->exists()) {
                    $candidate = "{$base}-{$suffix}";
                    $suffix++;
                }
                $product->slug = $candidate;
            }
        });
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function attributeValues(): BelongsToMany
    {
        return $this->belongsToMany(AttributeValue::class, 'product_attribute_values', 'product_id', 'attribute_value_id')
            ->with('attribute');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderByDesc('is_primary')->orderBy('sort_order');
    }

    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(Collection::class, 'collection_product', 'product_id', 'collection_id')
            ->using(CollectionProduct::class)
            ->withPivot('position')
            ->withTimestamps();
    }

    public function primaryImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->where('is_primary', true);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ProductTag::class, 'product_tag', 'product_id', 'product_tag_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class)->where('is_approved', true);
    }

    public function variations(): HasMany
    {
        return $this->hasMany(ProductVariation::class)->orderBy('sort_order');
    }

    public function defaultVariation(): HasOne
    {
        return $this->hasOne(ProductVariation::class)->where('is_default', true);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function wishlist(): HasMany
    {
        return $this->hasMany(Wishlist::class);
    }

    // Scopes
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true);
    }

    public function scopeInStock(Builder $query): Builder
    {
        return $query->where('stock_qty', '>', 0);
    }

    public function scopeOnSale(Builder $query): Builder
    {
        return $query->whereNotNull('compare_price')->whereColumn('compare_price', '>', 'price');
    }

    public function scopeForSeries(Builder $query, string $slug): Builder
    {
        return $query->whereHas('series', fn ($q) => $q->where('slug', $slug));
    }

    // Accessors
    public function getIsOnSaleAttribute(): bool
    {
        return !is_null($this->compare_price) && $this->compare_price > $this->price;
    }

    public function getDiscountPercentAttribute(): int
    {
        if (!$this->is_on_sale || !$this->compare_price) {
            return 0;
        }
        return (int) round((($this->compare_price - $this->price) / $this->compare_price) * 100);
    }

    public function getAverageRatingAttribute(): float
    {
        if (array_key_exists('reviews_avg_rating', $this->attributes)) {
            return (float) ($this->attributes['reviews_avg_rating'] ?? 5.0);
        }

        if ($this->relationLoaded('reviews')) {
            return (float) ($this->getRelation('reviews')->avg('rating') ?? 5.0);
        }

        return 5.0;
    }

    public function getPrimaryImageUrlAttribute(): ?string
    {
        $img = $this->relationLoaded('primaryImage')
            ? $this->getRelation('primaryImage')
            : null;

        if (!$img && $this->relationLoaded('images')) {
            $img = $this->getRelation('images')->firstWhere('is_primary', true)
                ?? $this->getRelation('images')->first();
        }

        return $img?->url;
    }

    public function getIsLowStockAttribute(): bool
    {
        return $this->stock_qty <= $this->low_stock_threshold && $this->stock_qty > 0;
    }

    public function getIsOutOfStockAttribute(): bool
    {
        return $this->stock_qty <= 0;
    }
}
