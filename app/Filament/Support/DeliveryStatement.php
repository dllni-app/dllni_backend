<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\DeliveryDisputes\DeliveryDisputeResource;
use App\Filament\Resources\DeliveryOrders\DeliveryOrderResource;
use App\Models\Dispute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;

final class DeliveryStatement
{
    public static function referenceFilter(Builder $query, string $reference): Builder
    {
        $reference = trim($reference);
        if ($reference === '') {
            return $query;
        }
        abort_unless(mb_strlen($reference) <= 160, 422);
        return $query->where(fn (Builder $scope) => $scope
            ->where('settlement_evidence_reference', strtoupper($reference))
            ->orWhere(fn (Builder $order) => $order
                ->whereIn('reference_type', [DeliveryOrder::class, 'delivery_order'])
                ->whereIn('reference_id', DeliveryOrder::query()->where('order_number', $reference)->select('id')))
            ->orWhere(fn (Builder $dispute) => $dispute
                ->whereIn('reference_type', [Dispute::class, 'dispute'])
                ->whereIn('reference_id', Dispute::query()->where('booking_type', 'delivery_order')->where('ticket_number', $reference)->select('id'))));
    }

    public static function actorFilter(Builder $query, string $actor): Builder
    {
        $actor = trim($actor);
        abort_unless(mb_strlen($actor) <= 100, 422);
        return $actor === '' ? $query : $query->whereHas('createdBy', fn (Builder $user) => $user->where('name', 'like', '%'.$actor.'%'));
    }

    /** Batch evidence resolution; no per-row related-record lookups. */
    public static function references(Collection $transactions, bool $includeLinks = true): array
    {
        $orders = DeliveryOrder::query()->whereIn('id', $transactions->filter(fn ($t) => in_array($t->reference_type, [DeliveryOrder::class, 'delivery_order'], true))->pluck('reference_id')->filter())
            ->get(['id', 'order_number'])->keyBy('id');
        $disputes = Dispute::query()->where('booking_type', 'delivery_order')
            ->whereIn('id', $transactions->filter(fn ($t) => in_array($t->reference_type, [Dispute::class, 'dispute'], true))->pluck('reference_id')->filter())
            ->get(['id', 'booking_type', 'ticket_number'])->keyBy('id');
        $canViewOrders = $includeLinks && DeliveryOrderResource::canViewAny();
        $canViewDisputes = $includeLinks && DeliveryDisputeResource::canViewAny();
        return $transactions->mapWithKeys(function (DeliveryFinancialTransaction $transaction) use ($orders, $disputes, $canViewOrders, $canViewDisputes): array {
            $order = in_array($transaction->reference_type, [DeliveryOrder::class, 'delivery_order'], true) ? $orders->get($transaction->reference_id) : null;
            $dispute = in_array($transaction->reference_type, [Dispute::class, 'dispute'], true) ? $disputes->get($transaction->reference_id) : null;
            return [$transaction->id => [
                'label' => $transaction->settlement_evidence_reference ?? $order?->order_number ?? $dispute?->ticket_number ?? '—',
                'url' => match (true) {
                    $order !== null && $canViewOrders => DeliveryOrderResource::getUrl('view', ['record' => $order]),
                    $dispute !== null && $canViewDisputes => DeliveryDisputeResource::getUrl('view', ['record' => $dispute]),
                    default => null,
                },
            ]];
        })->all();
    }

    public static function safeCsvText(string $value): string
    {
        // Protect spreadsheet consumers against formula injection in user text.
        return preg_match('/^[\s\x00-\x1f]*[=+@-]/u', $value) === 1 || preg_match('/^[\t\r\n]/', $value) === 1 ? "'".$value : $value;
    }
}
