<?php

declare(strict_types=1);

namespace Modules\Delivery\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Services\DeliveryOrderService;
use Modules\Delivery\Support\DeliveryWorkEligibility;

final class RestrictCompanyDispatchJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $companyId) {}

    public function handle(DeliveryOrderService $service): void
    {
        DeliveryOrder::query()->where('company_id', $this->companyId)->whereNull('driver_id')
            ->whereIn('status', ['searching_for_driver', 'dispatching', 'offered'])->select('id')->chunkById(100, function ($orders) use ($service): void {
                foreach ($orders as $row) {
                    DB::transaction(function () use ($row, $service): void {
                        $order = DeliveryOrder::query()->lockForUpdate()->find($row->id);
                        if ($order && (int) $order->company_id === $this->companyId && $order->driver_id === null
                            && in_array($order->status, ['searching_for_driver', 'dispatching', 'offered'], true)
                            && DeliveryWorkEligibility::lockCompanyForNewWork($this->companyId) === null) {
                            $company = \Modules\Delivery\Models\DeliveryCompany::query()->find($this->companyId);
                            $service->markStopped($order, $company?->platform_dispatch_paused_at !== null
                                ? 'Company dispatch paused by platform.' : 'Company is financially restricted.');
                        }
                    }, 3);
                }
            });
    }
}
