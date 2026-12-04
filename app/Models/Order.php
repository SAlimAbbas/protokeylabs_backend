<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'order_number',
        'user_id',
        'guest_email',
        'status',
        'payment_status',
        'payment_method',
        'razorpay_order_id',
        'razorpay_payment_id',
        'razorpay_signature',
        'refund_id',
        'payment_data',
        'subtotal',
        'discount_amount',
        'shipping_charge',
        'tax_amount',
        'total',
        'cod_charge',
        'coupon_id',
        'coupon_code',
        'coupon_discount',
        'shipping_name',
        'shipping_phone',
        'shipping_address_line1',
        'shipping_address_line2',
        'shipping_city',
        'shipping_state',
        'shipping_pincode',
        'shipping_country',
        'shipping_country_code',
        'shipping_state_code',
        'shipping_method',
        'display_currency',
        'fx_rate',
        'display_total',
        'customer_notes',
        'admin_notes',
        'tracking_number',
        'tracking_url',
        'shipping_carrier',
        'confirmed_at',
        'shipped_at',
        'delivered_at',
        'cancelled_at',
        'expires_at',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'payment_data' => 'array',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'shipping_charge' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'cod_charge' => 'decimal:2',
            'coupon_discount' => 'decimal:2',
            'fx_rate' => 'decimal:6',
            'display_total' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expires_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->order_number)) {
                do {
                    $candidate = 'PKL-' . now()->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
                } while (Order::where('order_number', $candidate)->exists());
                $order->order_number = $candidate;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->latest();
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, ['pending', 'confirmed']);
    }

    public function isRefundable(): bool
    {
        return $this->status === 'delivered' && $this->payment_status === 'paid';
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeByStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }
}
