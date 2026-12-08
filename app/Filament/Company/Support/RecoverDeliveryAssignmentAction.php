<?php

declare(strict_types=1);

namespace App\Filament\Company\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryOrderService;

final class RecoverDeliveryAssignmentAction
{
    public static function make(callable $scope, ?callable $allows = null): Action
    {
        $allows ??= fn (DeliveryOrder $record): bool => auth()->user()?->can('recoverAssignment', $record) === true;

        return Action::make('recover_assignment')
            ->label(__('delivery_company.workspace.recover_assignment'))
            ->icon('heroicon-o-arrow-path')->color('warning')
            ->authorize(fn (DeliveryOrder $record): bool => $allows($record))
            ->visible(fn (DeliveryOrder $record): bool => $allows($record) && app(DeliveryOrderService::class)->canRecoverAssignment($record))
            ->modalDescription(__('delivery_company.workspace.recovery_confirmation'))
            ->fillForm(fn (DeliveryOrder $record): array => ['expected_driver' => $record->driver_id, 'expected_accepted_at' => $record->accepted_at?->toIso8601String()])
            ->schema([
                Hidden::make('expected_driver')->required(),
                Hidden::make('expected_accepted_at')->required(),
                Textarea::make('reason')->label(__('delivery_company.orders.actions.cancel_reason'))->required()->maxLength(500),
            ])->action(function (DeliveryOrder $record, array $data) use ($scope, $allows): void {
                /** @var Builder $query */
                $query = $scope();
                $order = $query->findOrFail($record->id);
                abort_unless($allows($order), 403);
                try {
                    app(DeliveryOrderService::class)->recoverAssignment($order, (int) auth()->id(), (int) $data['expected_driver'], (string) $data['expected_accepted_at'], (string) $data['reason']);
                    $record->refresh();
                    Notification::make()->success()->title(__('delivery_company.workspace.recover_assignment'))->send();
                } catch (\InvalidArgumentException $e) {
                    $record->refresh();
                    Notification::make()->danger()->title(\App\Filament\Support\AdminExceptionMessage::forUser($e))->send();
                }
            });
    }
}
