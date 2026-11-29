<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

final class CleaningMaterialTypeQuantityRule extends Model
{
    private const SCOPE = ['room_type', 'room_size', 'cleaning_mode'];

    protected $fillable = [
        'cleaning_material_type_id', 'room_type', 'room_size', 'cleaning_mode',
        'quantity_per_room', 'is_active', 'requires_admin_resolution', 'migration_conflict',
    ];

    public function materialType(): BelongsTo
    {
        return $this->belongsTo(CleaningMaterialType::class, 'cleaning_material_type_id');
    }

    protected static function booted(): void
    {
        static::saving(function (self $rule): void {
            if (! ($rule->is_active ?? true) || ($rule->requires_admin_resolution ?? false)) {
                return;
            }
            $quantity = (float) $rule->quantity_per_room;
            if (! is_finite($quantity) || $quantity <= 0 || abs($quantity - round($quantity, 3)) > 0.000000001) {
                throw ValidationException::withMessages([
                    'quantity_per_room' => 'يجب تحديد كمية موجبة بدقة لا تتجاوز ثلاث منازل عشرية.',
                ]);
            }
            $existing = self::query()->where('cleaning_material_type_id', $rule->cleaning_material_type_id)
                ->where('is_active', true)->where('requires_admin_resolution', false)
                ->when($rule->exists, fn ($query) => $query->whereKeyNot($rule->getKey()))->get();
            foreach ($existing as $other) {
                if (self::specificity($rule) !== self::specificity($other) || ! self::overlaps($rule, $other)) {
                    continue;
                }
                // Identical scopes are duplicates even if they specify the same quantity.
                $sameScope = collect(self::SCOPE)->every(fn ($field) => $rule->{$field} === $other->{$field});
                if ($sameScope || abs($quantity - (float) $other->quantity_per_room) > 0.000000001) {
                    throw ValidationException::withMessages([
                        'quantity_per_room' => 'تتعارض قاعدة الكمية مع قاعدة أخرى بنفس الأولوية لهذا النوع من المواد.',
                    ]);
                }
            }
        });
    }

    public static function specificity(object $rule): int
    {
        return count(array_filter(self::SCOPE, static fn (string $field): bool => $rule->{$field} !== null));
    }

    public static function overlaps(object $first, object $second): bool
    {
        foreach (self::SCOPE as $field) {
            if ($first->{$field} !== null && $second->{$field} !== null && $first->{$field} !== $second->{$field}) {
                return false;
            }
        }

        return true;
    }

    public function casts(): array
    {
        return [
            'quantity_per_room' => 'float',
            'is_active' => 'boolean',
            'requires_admin_resolution' => 'boolean',
            'migration_conflict' => 'array',
        ];
    }
}
