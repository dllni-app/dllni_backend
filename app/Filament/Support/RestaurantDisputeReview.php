<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\RestaurantDisputes\RestaurantOrderDisputeResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Resturants\Enums\RestaurantDisputeStatus;
use Modules\Resturants\Models\RestaurantOrderDispute;

final class RestaurantDisputeReview
{
    public static function isOpen(RestaurantOrderDispute $dispute): bool
    {
        return in_array($dispute->status, [RestaurantDisputeStatus::Open, RestaurantDisputeStatus::UnderReview], true);
    }

    public static function canCloseWithoutAdjustment(RestaurantOrderDispute $dispute): bool
    {
        // Never overwrite a recorded financial decision or imply that money moved.
        return $dispute->status === RestaurantDisputeStatus::UnderReview
            && in_array($dispute->resolution_type, [null, '', 'close'], true)
            && (float) $dispute->refund_amount === 0.0
            && (float) $dispute->deduction_amount === 0.0;
    }

    public function start(RestaurantOrderDispute $dispute, string $reason): RestaurantOrderDispute
    {
        return $this->change($dispute, function (RestaurantOrderDispute $locked) use ($reason): void {
            if ($locked->status !== RestaurantDisputeStatus::Open) {
                $this->invalid('تم تغيير حالة النزاع. أعد تحميل الصفحة.');
            }

            $locked->update(['status' => RestaurantDisputeStatus::UnderReview->value, 'admin_note' => $reason]);
            $this->audit($locked, 'restaurant_dispute_review_started', $reason);
        }, $reason);
    }

    public function note(RestaurantOrderDispute $dispute, string $reason): RestaurantOrderDispute
    {
        return $this->change($dispute, function (RestaurantOrderDispute $locked) use ($reason): void {
            if (! self::isOpen($locked)) {
                $this->invalid('لا يمكن تعديل نزاع مغلق.');
            }

            $locked->update(['admin_note' => $reason]);
            $this->audit($locked, 'restaurant_dispute_note_updated', $reason);
        }, $reason);
    }

    public function close(RestaurantOrderDispute $dispute, string $reason): RestaurantOrderDispute
    {
        return $this->change($dispute, function (RestaurantOrderDispute $locked) use ($reason): void {
            if (! self::canCloseWithoutAdjustment($locked)) {
                $this->invalid('لا يمكن إغلاق نزاع يتضمن قراراً مالياً مسجلاً دون مراجعة مالية.');
            }

            // Preserve the existing no-adjustment close semantics. This marker
            // is not a transfer, refund confirmation or merchant ledger entry.
            $locked->update([
                'status' => RestaurantDisputeStatus::Closed->value,
                'resolution_type' => 'close',
                'resolved_by_user_id' => auth()->id(),
                'resolved_at' => now(),
                'payout_hold_status' => 'released',
                'admin_note' => $reason,
            ]);
            $this->audit($locked, 'restaurant_dispute_closed_without_adjustment', $reason);
        }, $reason);
    }

    private function change(RestaurantOrderDispute $dispute, callable $callback, string $reason): RestaurantOrderDispute
    {
        abort_unless(RestaurantOrderDisputeResource::canView($dispute) && RestaurantOrderDisputeResource::canEdit($dispute), 403);
        if (mb_trim($reason) === '' || mb_strlen($reason) > 2000) {
            $this->invalid('سبب الإجراء مطلوب (2000 حرف كحد أقصى).');
        }

        return DB::transaction(function () use ($dispute, $callback): RestaurantOrderDispute {
            $locked = RestaurantOrderDispute::query()->whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();
            abort_unless(RestaurantOrderDisputeResource::canView($locked) && RestaurantOrderDisputeResource::canEdit($locked), 403);
            $callback($locked);

            return $locked->refresh();
        }, 3);
    }

    private function audit(RestaurantOrderDispute $dispute, string $event, string $reason): void
    {
        activity('restaurant_order_disputes')->causedBy(auth()->user())->performedOn($dispute)
            ->withProperties(['reason' => $reason, 'status' => $dispute->status->value])
            ->log($event);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['reason' => $message]);
    }
}
