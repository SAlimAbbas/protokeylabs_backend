<?php

namespace App\Models;

use App\Models\Concerns\ReleasesUniqueOnSoftDelete;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Category extends Model
{
    use HasFactory, SoftDeletes, ReleasesUniqueOnSoftDelete;

    protected array $softDeleteUniqueColumns = [
        'slug' => 255,
    ];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'image',
        'parent_id',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Category $category) {
            if (empty($category->slug)) {
                $base = Str::slug($category->name) ?: 'category';
                $candidate = $base;
                $suffix = 2;
                while (static::withTrashed()->where('slug', $candidate)->exists()) {
                    $candidate = "{$base}-{$suffix}";
                    $suffix++;
                }
                $category->slug = $candidate;
            }
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
