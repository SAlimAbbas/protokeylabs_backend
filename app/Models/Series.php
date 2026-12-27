<?php

namespace App\Models;

use App\Models\Concerns\ReleasesUniqueOnSoftDelete;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Series extends Model
{
    use HasFactory, SoftDeletes, ReleasesUniqueOnSoftDelete;

    protected $table = 'series';

    protected array $softDeleteUniqueColumns = [
        'slug' => 255,
    ];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'cover_image',
        'accent_color',
        'is_active',
        'sort_order',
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
        static::creating(function (Series $series) {
            if (empty($series->slug)) {
                $series->slug = Str::slug($series->name);
            }
        });
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
