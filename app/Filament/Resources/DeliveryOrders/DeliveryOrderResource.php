<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryOrders;

use App\Filament\Concerns\AuthorizesPlatformAdminResource;
use App\Filament\Resources\DeliveryOrders\Pages\ListDeliveryOrders;
use App\Filament\Resources\DeliveryOrders\Pages\ViewDeliveryOrder;
use App\Filament\Resources\DeliveryOrders\Schemas\DeliveryOrderInfolist;
use App\Filament\Resources\DeliveryOrders\Tables\DeliveryOrdersTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Delivery\Models\DeliveryOrder;

final class DeliveryOrderResource extends Resource
{
    use AuthorizesPlatformAdminResource;

    protected static ?string $model = DeliveryOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $navigationLabel = 'طلبات التوصيل';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return \App\Filament\Support\AdminNavigationGroup::delivery();
    }

    public static function getModelLabel(): string
    {
        return __('admin_resources.delivery_order.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin_resources.delivery_order.plural');
    }

    public static function getNavigationTooltip(): ?string
    {
        return 'متابعة طلبات التوصيل عبر جميع الشركات والتدخل في الحالات الاستثنائية.';
    }

    public static function infolist(Schema $schema): Schema
    {
        return DeliveryOrderInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DeliveryOrdersTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'company',
            'driver.user',
            'source' => fn (\Illuminate\Database\Eloquent\Relations\MorphTo $source) => $source->morphWith([
                \Modules\Resturants\Models\Order::class => ['restaurant'],
                \Modules\Supermarket\Models\SmOrder::class => ['store'],
            ]),
        ]);
    }

    public static function canViewAny(): bool
    {
        return \App\Filament\Support\AdminDeliveryAccess::allows('platform_delivery_operations.view');
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function operationalActions(): array
    {
        return \App\Filament\Company\Support\DeliveryOrderActions::operations(
            fn () => self::getEloquentQuery(),
            fn (string $ability, DeliveryOrder $record): bool => self::canView($record)
                && \App\Filament\Support\AdminDeliveryAccess::allows('platform_delivery_operations.update')
                && ($ability !== 'recoverAssignment' || auth()->user()?->can($ability, $record) === true),
        );
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\OrderEventsRelationManager::class,
            RelationManagers\OrderAttemptsRelationManager::class,
            RelationManagers\OrderDisputesRelationManager::class,
            RelationManagers\OrderSupportCasesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeliveryOrders::route('/'),
            'view' => ViewDeliveryOrder::route('/{record}'),
        ];
    }
}
