<?php

declare(strict_types=1);

namespace Modules\Resturants\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Cart extends Model
{
    public function scopePersonal(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('group_checkout_scope', 0);
    }

    protected $casts = ['revision' => 'integer', 'promotion_pricing_required' => 'boolean'];

    protected $fillable = [
        'user_id',
        'restaurant_id',
    ];

    protected static function booted(): void
    {
        self::deleting(static fn (self $cart) => app(\Modules\User\Services\CommercePaymentAdmission::class)
            ->assertCartMutable('restaurant', (int) $cart->id));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }
}