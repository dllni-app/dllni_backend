<?php

declare(strict_types=1);

namespace App\Filament\Company\Widgets;

use App\Filament\Company\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Filament\Company\Support\OperationalOrders;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Actions\Action;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryOrder;

final class DeliveryAttentionWidget extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return DeliveryOrderResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table->heading(__('delivery_company.workspace.attention'))
            ->query(fn (): Builder => OperationalOrders::query(DeliveryOrderResource::getEloquentQuery(), 'attention'))
            ->columns([
                TextColumn::make('order_number')->label(__('delivery_company.orders.fields.order_number'))->searchable(),
                TextColumn::make('attention_reason')->label(__('delivery_company.workspace.attention'))->state(fn (DeliveryOrder $order) => OperationalOrders::reason($order))->badge()->color('warning'),
                TextColumn::make('status')->label(__('delivery_company.orders.fields.status'))->formatStateUsing(fn (string $state) => __('delivery_company.orders.enums.status.'.$state)),
                TextColumn::make('driver.first_name')->label(__('delivery_company.orders.fields.driver'))->placeholder('—'),
                TextColumn::make('updated_at')->label(__('delivery_company.workspace.last_update'))->since(),
            ])
            ->recordUrl(fn (DeliveryOrder $order): ?string => DeliveryOrderResource::canView($order) ? DeliveryOrderResource::getUrl('view', ['record' => $order], panel: 'company') : null)
            ->emptyStateHeading(__('delivery_company.workspace.no_attention'))
            ->headerActions([
                Action::make('view_all')->label(__('delivery_company.workspace.view_all'))
                    ->url(DeliveryOrderResource::getUrl('index', ['tab' => 'attention'], panel: 'company')),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('attention_priority')->orderBy('updated_at')->orderBy('id'))
            ->paginated([5, 10, 25])->poll('30s');
    }
}
