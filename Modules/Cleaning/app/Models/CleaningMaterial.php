<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

final class CleaningMaterial extends Model
{
    protected $fillable = ['name', 'image_path', 'cleaning_material_type_id', 'stock_quantity', 'low_stock_threshold', 'is_active'];

    public function hasStockOrHistory(): bool
    {
        return (float) $this->getOriginal('stock_quantity') !== 0.0
            || $this->bookingMaterials()->exists()
            || $this->inventoryMovements()->exists()
            || $this->quantityRules()->exists();
    }

    protected static function booted(): void
    {
        static::updating(function (self $material): void {
            if ($material->isDirty('cleaning_material_type_id') && $material->hasStockOrHistory()) {
                throw ValidationException::withMessages(['cleaning_material_type_id' => 'لا يمكن تغيير نوع مادة لها رصيد أو سجل مخزون.']);
            }
        });
        static::deleting(function (self $material): void {
            if ($material->hasStockOrHistory()) {
                throw ValidationException::withMessages(['material' => 'عطّل المادة بدلاً من حذف رصيدها أو سجلها.']);
            }
        });
    }

    public function materialType(): BelongsTo
    {
        return $this->belongsTo(CleaningMaterialType::class, 'cleaning_material_type_id');
    }

    public function quantityRules(): HasMany
    {
        return $this->hasMany(CleaningMaterialQuantityRule::class);
    }

    public function bookingMaterials(): HasMany
    {
        return $this->hasMany(CleaningBookingMaterial::class);
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(CleaningMaterialInventoryMovement::class);
    }

    public function casts(): array
    {
        return [
            'stock_quantity' => 'float',
            'low_stock_threshold' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public function isLowStock(): bool
    {
        return (float) $this->stock_quantity <= (float) $this->low_stock_threshold;
    }
}
