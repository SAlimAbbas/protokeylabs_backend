<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomOrderRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'reference_number',
        'user_id',
        'name',
        'email',
        'phone',
        'character_name',
        'series_reference',
        'size_preference',
        'budget_range',
        'notes',
        'reference_images',
        'status',
        'admin_notes',
        'quoted_price',
        'quoted_price_inr',
        'quoted_at',
    ];

    protected function casts(): array
    {
        return [
            'reference_images' => 'array',
            'quoted_price' => 'decimal:2',
            'quoted_price_inr' => 'decimal:2',
            'quoted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CustomOrderRequest $cor) {
            if (empty($cor->reference_number)) {
                $cor->reference_number = 'COR-' . strtoupper(bin2hex(random_bytes(3)));
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
