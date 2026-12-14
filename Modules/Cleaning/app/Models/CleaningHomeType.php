<?php

declare(strict_types=1);

namespace Modules\Cleaning\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

final class CleaningHomeType extends Model
{
    use SoftDeletes;

    public const SECTION_PROPERTY = 'property';

    public const SECTION_OCCASION = 'occasion';

    protected $fillable = [
        'section',
        'code',
        'booking_value',
        'area_pricing_draft',
        'title',
        'icon_key',
        'description',
        'sort_order',
        'is_active',
    ];

    public function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'area_pricing_draft' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForSection(Builder $query, string $section): Builder
    {
        return $query->where('section', $section);
    }

    protected static function booted(): void
    {
        self::creating(function (self $type): void {
            $section = mb_trim((string) $type->section);

            if (blank($type->code)) {
                $type->code = self::generateUniqueCode($section, (string) $type->title);
            }

            if (blank($type->booking_value)) {
                $type->booking_value = $type->code;
            }

            if ($type->sort_order === null) {
                $type->sort_order = ((int) static::query()
                    ->withTrashed()
                    ->where('section', $section)
                    ->max('sort_order')) + 1;
            }
        });
    }

    private static function generateUniqueCode(string $section, string $title): string
    {
        $baseCode = Str::slug($title, '_');

        if ($baseCode === '' || preg_match('/^[a-z0-9_]+$/', $baseCode) !== 1) {
            $prefix = $section !== '' ? $section : 'type';
            $baseCode = $prefix.'_'.mb_substr(sha1($title), 0, 10);
        }

        $baseCode = Str::limit($baseCode, 90, '');
        $code = $baseCode;
        $suffix = 2;

        while (self::query()
            ->withTrashed()
            ->where('section', $section)
            ->where('code', $code)
            ->exists()) {
            $suffixValue = '_'.$suffix;
            $code = Str::limit($baseCode, 100 - mb_strlen($suffixValue), '').$suffixValue;
            $suffix++;
        }

        return $code;
    }
}
