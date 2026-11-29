<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

final class CleaningMaterialUnit extends Model
{
    protected $fillable = ['name', 'code', 'symbol', 'is_active'];

    protected static function booted(): void
    {
        static::updating(function (self $unit): void {
            if ($unit->isDirty('code') && $unit->materialTypes()->exists()) {
                throw ValidationException::withMessages(['code' => 'لا يمكن تغيير رمز وحدة مرتبطة بأنواع المواد.']);
            }
        });
        static::deleting(function (self $unit): void {
            if ($unit->materialTypes()->exists() || CleaningBookingMaterial::query()->where('cleaning_material_unit_id', $unit->id)->exists()) {
                throw ValidationException::withMessages(['unit' => 'عطّل الوحدة بدلاً من حذف وحدة مستخدمة.']);
            }
        });
    }

    public function materialTypes(): HasMany
    {
        return $this->hasMany(CleaningMaterialType::class);
    }

    public function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
