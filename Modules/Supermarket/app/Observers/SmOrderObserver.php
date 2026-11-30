<?php

declare(strict_types=1);

namespace Modules\Supermarket\Observers;

use App\Notifications\NewSmOrderDashboardNotification;
use App\Services\Coupons\PlatformCouponRedemptionService;
use App\Services\MerchantOrderFinancialSnapshotService;
use App\Support\DashboardAdminRecipients;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Modules\User\Services\CommercePaymentAdmission;
use Modules\Supermarket\Enums\SmOrderStatus;
use Modules\Supermarket\Models\SmOrder;

final class SmOrderObserver
{
    public function __construct(
        private readonly MerchantOrderFinancialSnapshotService $financials,
        private readonly PlatformCouponRedemptionService $platformCoupons,
    ) {}

    public function creating(SmOrder $order): void
    {
        app(CommercePaymentAdmission::class)->assertCreation($order);
    }

    public function updating(SmOrder $order): void
    {
        app(CommercePaymentAdmission::class)->assertUpdate($order);
    }

    public function deleting(SmOrder $order): void
    {
        app(CommercePaymentAdmission::class)->assertDelete($order);
    }

    public function created(SmOrder $order): void
    {
        $this->financials->initializeSupermarket($order);

        $notify = static function () use ($order): void {
            $admins = DashboardAdminRecipients::all();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new NewSmOrderDashboardNotification($order->fresh()));
            }
        };
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($notify);
        } else {
            $notify();
        }
    }

    public function updated(SmOrder $order): void
    {
        if (! $order->wasChanged('status') || $order->status !== SmOrderStatus::Cancelled) {
            return;
        }

        \Illuminate\Support\Facades\DB::table('sm_order_promotion_applications')->where('order_id', $order->id)->where('status', 'applied')->update([
            'status' => 'reversed', 'reversed_at' => now(), 'reversal_reason' => (string) ($order->cancellation_reason ?? 'Supermarket order cancelled'),
        ]);
        $this->platformCoupons->reverseForOrder(
            $order,
            (string) ($order->cancellation_reason ?? 'Supermarket order cancelled'),
            auth()->id(),
        );
    }
}
