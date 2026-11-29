<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class CleaningEventType extends Model
{
    protected $fillable = ['name', 'slug', 'icon_key', 'description', 'sort_order', 'is_active'];

    protected static function booted(): void
    {
        self::creating(function (self $event): void {
            if (blank($event->slug)) {
                $base = Str::limit(Str::slug($event->name, '_'), 50, '') ?: 'event';
                $slug = $base;
                while (self::query()->where('slug', $slug)->exists()) {
                    $slug = $base.'_'.Str::lower(Str::random(8));
                }
                $event->slug = $slug;
            }
            $event->sort_order ??= ((int) self::query()->max('sort_order')) + 1;
        });
    }

    public function fields(): HasMany
    {
        return $this->hasMany(CleaningEventTypeField::class)->orderBy('sort_order');
    }

    public function specialServices(): BelongsToMany
    {
        return $this->belongsToMany(CleaningSpecialService::class, 'cleaning_event_type_special_services')->withTimestamps();
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(CleaningBooking::class);
    }

    public function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean'];
    }
}
