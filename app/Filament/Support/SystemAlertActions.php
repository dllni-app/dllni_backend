<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\SystemAlertStatus;
use App\Filament\Resources\SystemAlerts\SystemAlertResource;
use App\Models\SystemAlert;
use App\Services\DeliverySystemAlertGenerator;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryOrder;

final class SystemAlertActions
{
    public static function make(): array
    {
        return [
            Action::make('acknowledge')
                ->label('استلام التنبيه')->color('warning')
                ->authorize(fn (SystemAlert $record): bool => self::allowed($record))
                ->visible(fn (SystemAlert $record): bool => self::allowed($record) && $record->status === SystemAlertStatus::New)
                ->requiresConfirmation()
                ->action(fn (SystemAlert $record) => self::mutate($record, false)),
            Action::make('resolve')
                ->label('حل التنبيه')->color('success')
                ->authorize(fn (SystemAlert $record): bool => self::allowed($record))
                ->visible(fn (SystemAlert $record): bool => self::allowed($record) && $record->status !== SystemAlertStatus::Resolved)
                ->schema([Textarea::make('resolution_note')->label('ملاحظة الحل')->required()->maxLength(2000)])
                ->requiresConfirmation()
                ->action(fn (SystemAlert $record, array $data) => self::mutate($record, true, trim((string) $data['resolution_note']))),
        ];
    }

    private static function allowed(SystemAlert $alert): bool
    {
        return SystemAlertResource::canView($alert) && SystemAlertResource::canUpdateAlerts()
            && ($alert->booking_type !== 'delivery_order'
                || (AdminDeliveryAccess::allows('system_alerts.view') && AdminDeliveryAccess::allows('system_alerts.update')));
    }

    private static function mutate(SystemAlert $record, bool $resolve, ?string $note = null): void
    {
        $generator = app(DeliverySystemAlertGenerator::class);
        $changed = DB::transaction(function () use ($record, $resolve, $note, $generator): bool {
            // Lock the order first, matching the derived-alert generator.
            if ($record->booking_type === 'delivery_order') {
                DeliveryOrder::query()->lockForUpdate()->find($record->booking_id);
            }
            $alert = SystemAlert::query()->lockForUpdate()->findOrFail($record->id);
            abort_unless(self::allowed($alert), 403);
            if ($alert->status === SystemAlertStatus::Resolved
                || (! $resolve && $alert->status !== SystemAlertStatus::New)
                || ($resolve && ($note === null || $note === '' || mb_strlen($note) > 2000 || $generator->conditionPresent($alert)))) {
                return false;
            }

            $before = $alert->status?->value;
            $alert->update($resolve ? [
                'status' => SystemAlertStatus::Resolved->value,
                'resolved_at' => now(),
                'resolved_by' => auth()->id(),
                'resolution_note' => $note,
            ] : [
                'status' => SystemAlertStatus::Acknowledged->value,
                'acknowledged_at' => now(),
                'acknowledged_by' => auth()->id(),
            ]);
            activity('system_alerts')->performedOn($alert)->causedBy(auth()->user())
                ->withProperties(['from' => $before, 'to' => $alert->status->value, 'note' => $note])
                ->log($resolve ? 'system_alert_resolved' : 'system_alert_acknowledged');

            return true;
        }, 3);

        $record->refresh();
        if ($changed) {
            Notification::make()->success()->title($resolve ? 'تم حل التنبيه' : 'تم استلام التنبيه')->send();
        } else {
            Notification::make()->warning()->title('لم يتغير التنبيه')
                ->body('الحالة تغيرت أو ما زال سبب التنبيه قائماً. راجع السجل المرتبط.')->send();
        }
    }
}
