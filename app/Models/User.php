<?php

namespace App\Models;

use App\Notifications\QueuedResetPasswordNotification;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $attributes = [
        'auth_version' => 1,
        'is_active' => true,
    ];

    protected $fillable = [
        'name',
        'email',
        'pending_email',
        'password',
        'phone',
        'avatar',
        'google_id',
        'is_active',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'auth_version',
    ];

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new QueuedResetPasswordNotification($token));
    }

    public function getEmailForVerification(): string
    {
        return (string) ($this->pending_email ?: $this->email);
    }

    public function routeNotificationForMail($notification = null): string
    {
        if ($notification instanceof \Illuminate\Auth\Notifications\VerifyEmail && !empty($this->pending_email)) {
            return (string) $this->pending_email;
        }

        return (string) $this->email;
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function wishlist(): HasMany
    {
        return $this->hasMany(Wishlist::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function getAvatarUrlAttribute(): string
    {
        if ($this->avatar) {
            return $this->avatar;
        }
        $initial = urlencode($this->name ? substr($this->name, 0, 1) : 'U');
        return "https://ui-avatars.com/api/?name={$initial}&background=E8A03A&color=0E0E12&bold=true";
    }

    public function getTotalSpentAttribute(): float
    {
        return (float) $this->orders()
            ->where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->sum('total');
    }

    public function getOrderCountAttribute(): int
    {
        return $this->orders()->count();
    }
}
