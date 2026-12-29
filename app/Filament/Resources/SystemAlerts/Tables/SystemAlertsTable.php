<?php

declare(strict_types=1);

namespace App\Filament\Resources\SystemAlerts\Tables;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\SystemAlertStatus;
use App\Filament\Resources\SystemAlerts\SystemAlertResource;
use App\Models\SystemAlert;
use App\Support\BookingMorphTypeLabel;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

final class SystemAlertsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('alert_type')
                    ->label(__('cleaning_admin.system_alerts.fields.alert_type'))
                    ->badge()
                    ->color(fn ($state): string => self::alertTypeColor($state))
                    ->formatStateUsing(fn ($state): string => self::alertTypeLabel($state)),
                TextColumn::make('severity')
                    ->label(__('cleaning_admin.system_alerts.fields.severity'))
                    ->badge()
                    ->color(fn ($state): string => self::severityColor($state))
                    ->formatStateUsing(fn ($state): string => self::severityLabel($state)),
                TextColumn::make('status')
                    ->label(__('cleaning_admin.system_alerts.fields.status'))
                    ->badge()
                    ->color(fn ($state): string => self::statusColor($state))
                    ->formatStateUsing(fn ($state): string => self::statusLabel($state)),
                TextColumn::make('booking_type')
                    ->label(__('cleaning_admin.system_alerts.fields.booking_type'))
                    ->formatStateUsing(fn (?string $state): string => BookingMorphTypeLabel::resolve($state)),
                TextColumn::make('party_display')
                    ->label(__('cleaning_admin.system_alerts.fields.user'))
                    ->state(fn (SystemAlert $record): string => self::partyName($record))
                    ->description(fn (SystemAlert $record): string => self::partyPhone($record))
                    ->placeholder('-'),
                TextColumn::make('order_reference')
                    ->label(__('cleaning_admin.system_alerts.fields.order'))
                    ->state(fn (SystemAlert $record): string => (string) (
                        $record->booking?->order_number
                        ?? $record->booking?->booking_number
                        ?? ($record->booking instanceof \App\Models\Worker ? 'عامل #'.$record->booking->id : '-')
                    ))
                    ->placeholder('-'),
                TextColumn::make('payload.message')
                    ->label(__('cleaning_admin.system_alerts.fields.message'))
                    ->placeholder('-')
                    ->limit(60)
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label(__('cleaning_admin.system_alerts.fields.created_at'))
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('booking_type')->label('القسم')->options([
                    'cleaning' => 'التنظيف',
                    'restaurant_order' => 'المطاعم',
                    'supermarket_order' => 'السوبرماركت',
                    'delivery_order' => 'التوصيل',
                ])->query(fn (\Illuminate\Database\Eloquent\Builder $query, array $data): \Illuminate\Database\Eloquent\Builder => match ($data['value'] ?? null) {
                    'cleaning' => $query->whereIn('booking_type', ['cleaning_booking', \Modules\Cleaning\Models\CleaningBooking::class, 'event_booking', \Modules\Cleaning\Models\EventBooking::class, 'worker', \App\Models\Worker::class]),
                    'restaurant_order' => $query->whereIn('booking_type', ['restaurant_order', \Modules\Resturants\Models\Order::class]),
                    'supermarket_order' => $query->whereIn('booking_type', ['supermarket_order', \Modules\Supermarket\Models\SmOrder::class]),
                    'delivery_order' => $query->whereIn('booking_type', ['delivery_order', \Modules\Delivery\Models\DeliveryOrder::class]),
                    default => $query,
                }),
                SelectFilter::make('status')
                    ->label(__('cleaning_admin.system_alerts.fields.status'))
                    ->options(collect(SystemAlertStatus::cases())->mapWithKeys(fn (SystemAlertStatus $case): array => [$case->value => $case->label()])->all()),
                SelectFilter::make('severity')
                    ->label(__('cleaning_admin.system_alerts.fields.severity'))
                    ->options(collect(AlertSeverity::cases())->mapWithKeys(fn (AlertSeverity $case): array => [$case->value => $case->label()])->all()),
            ])
            ->recordActions([
                ViewAction::make()->label(__('cleaning_admin.shared.actions.view')),
                ...\App\Filament\Support\SystemAlertActions::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    private static function alertTypeLabel(AlertType|string|null $type): string
    {
        $type = $type instanceof AlertType ? $type : ($type ? AlertType::tryFrom($type) : null);
        return $type?->label() ?? '-';
    }

    private static function alertTypeColor(AlertType|string|null $type): string
    {
        $type = $type instanceof AlertType ? $type : ($type ? AlertType::tryFrom($type) : null);
        return match ($type) {
            AlertType::SOSTriggered,
            AlertType::DeliveryDispatchExhausted,
            AlertType::StaleDriverLocation,
            AlertType::WorkerLocationDisabled => 'danger',
            AlertType::OverdueCompletion,
            AlertType::TimeExpired,
            AlertType::StalledProgress,
            AlertType::ReadyPickupOverdue => 'warning',
            AlertType::FrozenGPS => 'info',
            default => 'gray',
        };
    }

    private static function severityLabel(AlertSeverity|string|null $severity): string
    {
        $severity = $severity instanceof AlertSeverity ? $severity : ($severity ? AlertSeverity::tryFrom($severity) : null);
        return $severity?->label() ?? '-';
    }

    private static function severityColor(AlertSeverity|string|null $severity): string
    {
        $severity = $severity instanceof AlertSeverity ? $severity : ($severity ? AlertSeverity::tryFrom($severity) : null);
        return match ($severity) {
            AlertSeverity::Critical => 'danger',
            AlertSeverity::High => 'warning',
            AlertSeverity::Medium => 'info',
            default => 'gray',
        };
    }

    private static function statusLabel(SystemAlertStatus|string|null $status): string
    {
        $status = $status instanceof SystemAlertStatus ? $status : ($status ? SystemAlertStatus::tryFrom($status) : null);
        return $status?->label() ?? '-';
    }

    private static function partyName(SystemAlert $record): string
    {
        $booking = $record->booking;
        if ($booking instanceof \App\Models\Worker) {
            return (string) ($booking->user?->name ?: $booking->first_name ?: ($record->payload['worker_name'] ?? 'عامل #'.$booking->id));
        }

        return (string) (
            $booking?->customer?->name
            ?? $booking?->user?->name
            ?? ($record->payload['worker_name'] ?? null)
            ?? '-'
        );
    }

    private static function partyPhone(SystemAlert $record): string
    {
        $booking = $record->booking;
        if ($booking instanceof \App\Models\Worker) {
            return (string) ($booking->user?->phone ?: ($record->payload['worker_phone'] ?? 'لا يوجد هاتف'));
        }

        return (string) (
            $booking?->customer?->phone
            ?? $booking?->user?->phone
            ?? ($record->payload['worker_phone'] ?? 'لا يوجد هاتف')
        );
    }

    private static function statusColor(SystemAlertStatus|string|null $status): string
    {
        $status = $status instanceof SystemAlertStatus ? $status : ($status ? SystemAlertStatus::tryFrom($status) : null);
        return match ($status) {
            SystemAlertStatus::New => 'warning',
            SystemAlertStatus::Acknowledged => 'info',
            SystemAlertStatus::Resolved => 'success',
            default => 'gray',
        };
    }
}
