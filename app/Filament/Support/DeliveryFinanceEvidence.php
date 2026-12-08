<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Pages\PlatformFinancialOperations;
use App\Filament\Resources\DeliveryCompanies\DeliveryCompanyResource;
use App\Filament\Resources\DeliveryDrivers\DeliveryDriverResource;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;

/** Bounded read projection; only link records the current platform actor can open. */
final class DeliveryFinanceEvidence
{
    public static function samples(array $samples): array
    {
        $byKind = collect($samples)->groupBy('kind');
        $orders = DeliveryOrder::query()->whereIn('id', $byKind->get('order', collect())->pluck('id'))->get()->keyBy('id');
        $drivers = DeliveryDriver::query()->whereIn('id', $byKind->get('driver', collect())->pluck('id'))->get()->keyBy('id');
        $accounts = DeliveryFinancialAccount::query()->whereIn('id', $byKind->get('account', collect())->pluck('id'))->with('owner')->get()->keyBy('id');
        $transactions = DeliveryFinancialTransaction::query()->whereIn('id', $byKind->get('transaction', collect())->pluck('id'))->with('account.owner')->get()->keyBy('id');

        return array_map(function (array $sample) use ($orders, $drivers, $accounts, $transactions): array {
            $record = match ($sample['kind']) {
                'order' => $orders->get($sample['id']),
                'driver' => $drivers->get($sample['id']),
                'account' => $accounts->get($sample['id']),
                'transaction' => $transactions->get($sample['id']),
                default => null,
            };
            $account = $record instanceof DeliveryFinancialTransaction ? $record->account : ($record instanceof DeliveryFinancialAccount ? $record : null);
            $url = match (true) {
                $record instanceof DeliveryOrder && DeliveryOrderResource::canView($record) => DeliveryOrderResource::getUrl('view', ['record' => $record]),
                $record instanceof DeliveryDriver && DeliveryDriverResource::canView($record) => DeliveryDriverResource::getUrl('view', ['record' => $record]),
                $account?->owner instanceof DeliveryCompany && PlatformFinancialOperations::canAccess() => PlatformFinancialOperations::getUrl([
                    'focus' => 'delivery', 'company' => $account->owner_id, 'owner' => 'company', 'currency' => $account->currency,
                    ...($record instanceof DeliveryFinancialTransaction ? ['transaction' => (string) $record->id] : []),
                ]),
                default => null,
            };
            $label = match (true) {
                $record instanceof DeliveryOrder => $record->order_number,
                $record instanceof DeliveryDriver => $record->first_name,
                $account !== null => ($account->owner?->name ?? $account->owner?->first_name ?? '—').' · '.$account->currency
                    .($record instanceof DeliveryFinancialTransaction ? ' · '.($record->created_at?->format('Y-m-d H:i') ?? '—') : ''),
                default => '—',
            };
            return [...$sample, 'label' => $label, 'url' => $url];
        }, $samples);
    }
}
