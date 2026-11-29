<?php

declare(strict_types=1);

namespace App\Filament\Resources\CleaningBookings\Actions;

use App\Filament\Resources\CleaningBookings\CleaningBookingResource;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Enums\CleaningBookingSessionStatus;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Enums\CleaningBookingWorkerAssignmentStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSessionWorkerAssignment;
use Modules\Cleaning\Services\CleaningLifecycleNotificationService;
use Modules\Cleaning\Services\CleaningMaterialInventoryService;

/** Single adapter for the existing legacy administrative cancellation workflow. */
final class CancelCleaningBookingAction
{
    public static function make(?Closure $afterCancellation = null): Action
    {
        return Action::make('cancel_booking')
            ->label('إلغاء الحجز')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->authorize(fn (CleaningBooking $record): bool => self::canManage($record))
            ->visible(fn (CleaningBooking $record): bool => self::canManage($record) && self::canCancel($record))
            ->requiresConfirmation()
            ->modalHeading('إلغاء الحجز')
            ->modalDescription('سيتم إلغاء الحجز وإبلاغ العميل والعاملين المرتبطين به. لا يتم تطبيق غرامة تلقائية على العميل أو العامل عند الإلغاء الإداري.')
            ->form([
                Textarea::make('reason')->label('سبب الإلغاء')->required()->maxLength(1000),
            ])
            ->action(function (CleaningBooking $record, array $data) use ($afterCancellation): void {
                abort_unless(self::canManage($record), 403);

                // Read the transition's original state under the same lock as the write.
                $result = DB::transaction(function () use ($record, $data): ?array {
                    $booking = CleaningBooking::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
                    abort_if($booking->contract_version === 'v3', 409, 'V3_CANCELLATION_POLICY_REQUIRED');
                    abort_unless(self::canManage($booking), 403);

                    if (! self::canCancel($booking)) {
                        return null;
                    }

                    $fromStatus = (string) ($booking->status?->value ?? $booking->status);
                    $cancelledAt = now();
                    $reason = mb_trim((string) ($data['reason'] ?? ''));
                    abort_if($reason === '' || mb_strlen($reason) > 1000, 422);
                    $sessionIds = $booking->sessions()
                        ->whereNotIn('status', CleaningBookingSessionStatus::terminalValues())
                        ->pluck('id');

                    if ($sessionIds->isNotEmpty()) {
                        CleaningBookingSessionWorkerAssignment::query()
                            ->whereIn('cleaning_booking_session_id', $sessionIds)
                            ->whereNotIn('status', [
                                CleaningBookingWorkerAssignmentStatus::Completed->value,
                                CleaningBookingWorkerAssignmentStatus::Rejected->value,
                                CleaningBookingWorkerAssignmentStatus::Withdrawn->value,
                                CleaningBookingWorkerAssignmentStatus::Cancelled->value,
                            ])
                            ->update([
                                'status' => CleaningBookingWorkerAssignmentStatus::Cancelled->value,
                                'released_at' => $cancelledAt,
                                'released_reason' => 'ألغت الإدارة الحجز: '.$reason,
                            ]);

                        $booking->sessions()->whereIn('id', $sessionIds)->update([
                            'status' => CleaningBookingSessionStatus::Cancelled->value,
                            'cancelled_at' => $cancelledAt,
                            'cancellation_reason' => $reason,
                            'cancelled_by_role' => 'admin',
                        ]);
                    }

                    $booking->forceFill([
                        'status' => CleaningBookingStatus::Cancelled,
                        'cancelled_at' => $cancelledAt,
                        'cancellation_reason' => $reason,
                        'cancelled_by_role' => 'admin',
                        'cancellation_fee' => 0,
                    ])->save();

                    app(CleaningMaterialInventoryService::class)->releaseForBooking($booking);

                    return [$booking->fresh(), $fromStatus];
                });

                if ($result === null) {
                    Notification::make()->title('تعذر إلغاء الحجز في حالته الحالية')->danger()->send();
                    return;
                }

                [$cancelled, $fromStatus] = $result;
                app(CleaningLifecycleNotificationService::class)->notifyCustomer(
                    booking: $cancelled,
                    canonicalType: 'cleaning.booking.admin_cancelled',
                    action: 'admin_cancelled',
                    actorRole: 'admin',
                    fromStatus: $fromStatus,
                    occurredAt: $cancelled->cancelled_at?->toIso8601String(),
                    extraData: [
                        'cancellationReason' => $cancelled->cancellation_reason,
                        'cancellation_reason' => $cancelled->cancellation_reason,
                    ],
                );

                $record->setRawAttributes($cancelled->getAttributes(), true);
                $record->unsetRelations();
                if ($afterCancellation !== null) {
                    $afterCancellation($cancelled);
                }

                Notification::make()->title('تم إلغاء الحجز بنجاح')->success()->send();
            });
    }

    private static function canManage(CleaningBooking $record): bool
    {
        return CleaningBookingResource::canView($record) && CleaningBookingResource::canEdit($record);
    }

    private static function canCancel(CleaningBooking $record): bool
    {
        return $record->contract_version !== 'v3' && ! in_array($record->status, [
            CleaningBookingStatus::Completed,
            CleaningBookingStatus::Cancelled,
            CleaningBookingStatus::UnderDispute,
            CleaningBookingStatus::PartiallyCompleted,
        ], true);
    }
}
