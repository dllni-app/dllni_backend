<?php

declare(strict_types=1);

namespace Modules\Resturants\Observers;

use App\Notifications\NewRestaurantOrderDashboardNotification;
use App\Services\Coupons\PlatformCouponRedemptionService;
use App\Services\MerchantOrderFinancialSnapshotService;
use App\Support\DashboardAdminRecipients;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Modules\User\Services\CommercePaymentAdmission;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Services\RestaurantInventoryConsumptionService;

final class OrderObserver
{
    public function __construct(
        private readonly MerchantOrderFinancialSnapshotService $financials,
        private readonly PlatformCouponRedemptionService $platformCoupons,
    ) {}

    public function creating(Order $order): void
    {
        app(CommercePaymentAdmission::class)->assertCreation($order);
    }

    public function updating(Order $order): void
    {
        app(CommercePaymentAdmission::class)->assertUpdate($order);
    }

    public function deleting(Order $order): void
    {
        app(CommercePaymentAdmission::class)->assertDelete($order);
    }

    public function created(Order $order): void
    {
        $this->financials->initializeRestaurant($order);

        $notify = static function () use ($order): void {
            $admins = DashboardAdminRecipients::all();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new NewRestaurantOrderDashboardNotification($order->fresh()));
            }
        };
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($notify);
        } else {
            $notify();
        }
    }

    public function updated(Order $order): void
    {
        if (! $order->wasChanged('status') || $order->status !== OrderStatus::Cancelled) {
            return;
        }

        $order->promotionApplications()->where('status', 'applied')->update([
            'status' => 'reversed',
            'reversed_at' => now(),
            'reversal_reason' => (string) ($order->cancellation_reason ?? 'Restaurant order cancelled'),
        ]);

        // Restore recorded ingredient consumption once for any cancellation path.
        app(RestaurantInventoryConsumptionService::class)->restore($order);

        $this->platformCoupons->reverseForOrder(
            $order,
            (string) ($order->cancellation_reason ?? 'Restaurant order cancelled'),
            auth()->id(),
        );
    }
}