<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;

/** Semantic status labels: a false flag is not necessarily an error. */
final class AdminBooleanStatus
{
    private const STATES = [
        'is_active' => ['active', 'inactive', 'success', 'gray'],
        'is_available' => ['available', 'unavailable', 'success', 'gray'],
        'is_suspended' => ['suspended', 'not_suspended', 'danger', 'gray'],
        'is_low_stock' => ['low_stock', 'sufficient_stock', 'warning', 'success'],
        'is_default' => ['default', 'not_default', 'gray', 'gray'],
        'is_featured' => ['featured', 'not_featured', 'gray', 'gray'],
        'is_repeatable' => ['repeatable', 'not_repeatable', 'gray', 'gray'],
        'has_active_assignment' => ['active_assignment', 'no_active_assignment', 'gray', 'gray'],
    ];

    public static function column(string $name, ?string $meaning = null): TextColumn
    {
        $meaning ??= $name;

        return TextColumn::make($name)
            ->badge()
            ->placeholder(fn (): string => __('admin_boolean_status.unknown'))
            ->formatStateUsing(fn (mixed $state): string => self::label($meaning, $state))
            ->color(fn (mixed $state): string => self::color($meaning, $state));
    }

    public static function entry(string $name, ?string $meaning = null): TextEntry
    {
        $meaning ??= $name;

        return TextEntry::make($name)
            ->badge()
            ->placeholder(fn (): string => __('admin_boolean_status.unknown'))
            ->formatStateUsing(fn (mixed $state): string => self::label($meaning, $state))
            ->color(fn (mixed $state): string => self::color($meaning, $state));
    }

    public static function label(string $meaning, mixed $state): string
    {
        $index = self::index($state);

        return __('admin_boolean_status.'.($index === null ? 'unknown' : self::STATES[$meaning][$index]));
    }

    public static function color(string $meaning, mixed $state): string
    {
        $index = self::index($state);

        return $index === null ? 'gray' : self::STATES[$meaning][$index + 2];
    }

    private static function index(mixed $state): ?int
    {
        return match ($state) {
            true, 1, '1' => 0,
            false, 0, '0' => 1,
            default => null,
        };
    }
}
