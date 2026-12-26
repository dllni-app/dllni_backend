<?php

declare(strict_types=1);

namespace App\Providers;

use App\Filament\Support\Assets\ContentHashedAlpineComponent;
use App\Filament\Support\Assets\ContentHashedCss;
use App\Filament\Support\Assets\ContentHashedJs;
use App\Filament\Tables\DashboardTable;
use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\ServiceProvider;

final class FilamentCompatibilityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(Table::class, DashboardTable::class);
        $this->app->bind(Js::class, ContentHashedJs::class);
        $this->app->bind(Css::class, ContentHashedCss::class);
        $this->app->bind(AlpineComponent::class, ContentHashedAlpineComponent::class);

        if (
            ! class_exists(\Filament\Infolists\Components\Section::class, false)
            && class_exists(\Filament\Schemas\Components\Section::class)
        ) {
            class_alias(
                \Filament\Schemas\Components\Section::class,
                \Filament\Infolists\Components\Section::class
            );
        }
    }

    public function boot(): void
    {
        Table::configureUsing(
            static fn (Table $table): Table => $table->defaultSort(
                static function (Builder $query): Builder {
                    $model = $query->getModel();
                    $createdAtColumn = $model->getCreatedAtColumn();

                    if ($model->usesTimestamps() && filled($createdAtColumn)) {
                        return $query->orderByDesc($model->qualifyColumn($createdAtColumn));
                    }

                    return $query->orderByDesc($model->getQualifiedKeyName());
                }
            )
        );
    }
}
