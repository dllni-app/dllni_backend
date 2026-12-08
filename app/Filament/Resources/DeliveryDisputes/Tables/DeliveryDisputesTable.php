<?php

declare(strict_types=1);

namespace App\Filament\Resources\DeliveryDisputes\Tables;

use App\Enums\DisputeCategory;
use App\Enums\DisputeStatus;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryCompany;

final class DeliveryDisputesTable
{
    public static function configure(Table $table):Table
    {
        return $table
            ->columns([
                TextColumn::make('ticket_number')->label('رقم النزاع')->searchable()->sortable()->copyable()
                    ->description(fn ($record): ?string => $record->category?->label()),
                TextColumn::make('booking.order_number')->label('طلب التوصيل')->searchable()->placeholder('—')
                    ->description(fn ($record): ?string => $record->booking?->company?->name),
                TextColumn::make('booking.company.name')->label('الشركة')->searchable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deliveryIncidentDriver.first_name')->label('المندوب المسجل عند النزاع')->searchable()->placeholder('بحاجة إلى مراجعة')
                    ->description(fn ($record): ?string => $record->deliveryIncidentCompany && $record->deliveryIncidentCompany->id !== $record->booking?->company_id
                        ? 'شركة الواقعة: '.$record->deliveryIncidentCompany->name : null),
                TextColumn::make('booking.customer_name')->label('العميل')->searchable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('category')->label('الفئة')->formatStateUsing(fn($state):string=>$state?->label()??'—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('resolution')->label(__('delivery_admin.operations.outcome'))->formatStateUsing(fn ($state): string => $state?->label() ?? '—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label('الحالة')->badge()->formatStateUsing(fn($state):string=>$state?->label()??'—'),
                TextColumn::make('created_at')->label('تاريخ الإنشاء')->dateTime('Y-m-d H:i')->sortable(),
            ])
            ->filters([
                \Filament\Tables\Filters\TernaryFilter::make('open_cases')->label('نزاعات مفتوحة')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereIn('status', ['open', 'under_review']),
                        false: fn (Builder $query): Builder => $query->whereNotIn('status', ['open', 'under_review']),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                SelectFilter::make('status')->label('الحالة')->options(
                    collect(DisputeStatus::cases())->mapWithKeys(fn(DisputeStatus $s):array=>[$s->value=>$s->label()])->all()
                ),
                SelectFilter::make('resolution')->label(__('delivery_admin.operations.outcome'))->options(
                    collect(\App\Enums\DisputeResolution::cases())->mapWithKeys(fn ($resolution): array => [$resolution->value => $resolution->label()])->all()
                ),
                SelectFilter::make('category')->label('الفئة')->options(
                    collect(DisputeCategory::cases())->mapWithKeys(fn(DisputeCategory $c):array=>[$c->value=>$c->label()])->all()
                ),
                Filter::make('company_id')->label('شركة التوصيل')->form([
                    Select::make('company_id')->label('الشركة')
                        ->options(fn():array=>DeliveryCompany::query()->orderBy('name')->pluck('name','id')->all())
                        ->searchable(),
                ])->query(fn(Builder $query,array $data):Builder=>$query->when(
                    $data['company_id']??null,
                    fn(Builder $q,$companyId):Builder=>$q->whereHas('booking',fn(Builder $order):Builder=>$order->where('company_id',$companyId))
                )),
            ])
            ->modifyQueryUsing(fn(Builder $query):Builder=>$query->with(['booking.company','booking.driver']))
            ->recordActions([ViewAction::make()])
            ->defaultSort('created_at','asc');
    }
}
