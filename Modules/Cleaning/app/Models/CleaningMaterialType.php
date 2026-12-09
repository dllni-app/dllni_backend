<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CleaningMaterialType extends Model
{
    protected $fillable = ['name', 'cleaning_material_unit_id', 'price_per_unit', 'category_key', 'icon_key', 'is_active'];

    public function hasInventoryOrCatalogReferences(): bool
    {
        return $this->materials()->exists()
            || CleaningBookingMaterial::query()->where('cleaning_material_type_id', $this->id)->exists()
            || DB::table('cleaning_time_period_materials')->where('cleaning_material_type_id', $this->id)->exists()
            || CleaningV3CatalogItem::query()->where('source_type', 'material')->where('source_id', $this->id)->exists();
    }

    protected static function booted(): void
    {
        static::updating(function (self $type): void {
            if ($type->isDirty('cleaning_material_unit_id') && $type->hasInventoryOrCatalogReferences()) {
                throw ValidationException::withMessages(['cleaning_material_unit_id' => 'لا يمكن تغيير وحدة مادة مرتبطة بالمخزون أو الكتالوج أو الحجوزات.']);
            }
        });
        static::deleting(function (self $type): void {
            if ($type->hasInventoryOrCatalogReferences() || $type->quantityRules()->exists()) {
                throw ValidationException::withMessages(['material' => 'عطّل نوع المادة بدلاً من حذف البيانات المرتبطة به.']);
            }
        });
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(CleaningMaterialUnit::class, 'cleaning_material_unit_id');
    }

    public function materials(): HasMany
    {
        return $this->hasMany(CleaningMaterial::class);
    }

    public function quantityRules(): HasMany
    {
        return $this->hasMany(CleaningMaterialTypeQuantityRule::class);
    }

    /** Canonical source for a new catalog price snapshot, never a historical quote lookup. */
    public function catalogUnitPrice(): ?string
    {
        if (! $this->is_active || ! $this->unit?->is_active
            || ! is_finite($this->price_per_unit) || $this->price_per_unit <= 0) {
            return null;
        }

        return number_format($this->price_per_unit, 2, '.', '');
    }

    public function casts(): array
    {
        return ['price_per_unit' => 'float', 'is_active' => 'boolean'];
    }
}
