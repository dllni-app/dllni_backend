<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Models\Worker;
use App\Models\User;
use App\Notifications\Cleaning\NewOrderRequestNotification;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSpecialService;
use Modules\Cleaning\Models\CleaningEquipmentReservation;
use Modules\Cleaning\Models\CleaningSpecialServiceEquipment;

final class CleaningSpecialOperationsReportService
{
    /** @return array<string,mixed> */
    public function overview(): array
    {
        // These are recorded catalog charges, not cash receipts. Financial
        // settlement continues to be sourced from the canonical ledger.
        $lines = CleaningBookingSpecialService::query();
        $quoted = round((float) (clone $lines)->sum('total_price'), 2);
        $itemTotals = round((float) DB::table('cleaning_booking_special_service_items')
            ->sum('total_price'), 2);
        // Historical lines without item snapshots are valid recorded charges,
        // not discrepancies in an itemized invoice.
        $itemizedLines = (clone $lines)->whereHas('items');
        $itemizedLineTotal = round((float) (clone $itemizedLines)->sum('total_price'), 2);
        $completed = round((float) CleaningBookingSpecialService::query()
            ->where('execution_status', 'completed')
            ->sum('total_price'), 2);

        $statusGroups = CleaningEquipmentReservation::query()->whereNull('payment_quote_id')
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status')->map(fn ($n): int => (int) $n)->all();

        $assetStatuses = CleaningSpecialServiceEquipment::query()
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')->pluck('total', 'status')->map(fn ($n): int => (int) $n)->all();

        $workerIds = Worker::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('is_suspended')->orWhere('is_suspended', false))
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $load = app(CleaningSpecialistFairnessRankingService::class)
            ->recentAcceptedSpecialistWorkload($workerIds);
        $names = Worker::query()->whereIn('id', $workerIds)
            ->with('user')->get()->keyBy('id');
        $offers = $this->recordedSpecialServiceOffers($names, max(1, (int) config('cleaning_specialist_planning.fairness_lookback_days', 30)));

        $workers = collect($workerIds)->map(function (int $workerId) use ($names, $load, $offers): array {
            $worker = $names->get($workerId);
            return [
                'workerId' => $workerId,
                'name' => (string) ($worker?->user?->name ?? $worker?->first_name ?? ('#'.$workerId)),
                'recentAcceptedSlots' => (int) ($load[$workerId]['count'] ?? 0),
                'recordedSpecialServiceOffers' => (int) ($offers[$workerId] ?? 0),
                'latestAcceptance' => $load[$workerId]['last'] ?? null,
            ];
        })->sort(fn (array $a, array $b): int =>
            ($a['recentAcceptedSlots'] <=> $b['recentAcceptedSlots'])
            ?: strcmp($a['latestAcceptance'] ?? '', $b['latestAcceptance'] ?? '')
            ?: ($a['workerId'] <=> $b['workerId'])
        )->values()->all();

        // V3 stores the executed special-service quantities and amounts per
        // visit, not as legacy booking-level add-on rows.
        $v3 = [];
        $v3Count = $v3CompletedCount = 0;
        $v3Amount = $v3CompletedAmount = '0.00';
        $specialItems = DB::table('cleaning_v3_catalog_items')->where('source_type', 'special_service')
            ->get(['catalog_version_id', 'item_key', 'source_id'])
            ->keyBy(fn ($item) => $item->catalog_version_id.'|'.$item->item_key);
        DB::table('cleaning_booking_sessions as s')->join('cleaning_bookings as b', 'b.id', '=', 's.cleaning_booking_id')
            ->where('b.contract_version', 'v3')->where('s.status', '!=', 'superseded')
            ->where('s.special_services_total', '>', 0)
            ->select('s.id', 's.status', 's.pricing_snapshot', 'b.catalog_version_id')
            ->chunkById(200, function ($sessions) use ($specialItems, &$v3, &$v3Count, &$v3CompletedCount, &$v3Amount, &$v3CompletedAmount): void {
                foreach ($sessions as $session) {
                    $snapshot = json_decode((string) $session->pricing_snapshot, true);
                    foreach ($snapshot['taskGroups'] ?? [] as $group) {
                        $item = $specialItems->get($session->catalog_version_id.'|'.($group['itemKey'] ?? ''));
                        if ($item === null) {
                            continue;
                        }
                        $name = (string) ($group['label'] ?? $item->item_key);
                        $key = $item->source_id.'|'.$name;
                        $row = $v3[$key] ?? ['serviceId' => (int) $item->source_id, 'name' => $name, 'lines' => 0, 'recordedCharges' => '0.00'];
                        $amount = (string) ($group['estimatedBaseAmountSyp'] ?? '0.00');
                        $row['lines']++;
                        $row['recordedCharges'] = bcadd($row['recordedCharges'], $amount, 2);
                        $v3[$key] = $row;
                        $v3Count++;
                        $v3Amount = bcadd($v3Amount, $amount, 2);
                        if ($session->status === 'completed') {
                            $v3CompletedCount++;
                            $v3CompletedAmount = bcadd($v3CompletedAmount, $amount, 2);
                        }
                    }
                }
            }, 's.id', 'id');

        $catalogLines = CleaningBookingSpecialService::query()
            ->selectRaw('cleaning_special_service_id, service_name, COUNT(*) as bookings_count, SUM(total_price) as recorded_charges')
            ->groupBy('cleaning_special_service_id', 'service_name')
            ->orderByDesc('recorded_charges')->limit(20)->get()->map(fn ($row): array => [
                'serviceId' => (int) $row->cleaning_special_service_id,
                'name' => (string) $row->service_name,
                'lines' => (int) $row->bookings_count,
                'recordedCharges' => round((float) $row->recorded_charges, 2),
            ])->all();

        $catalogLines = collect(array_merge($catalogLines, array_values($v3)))
            ->groupBy(fn ($row) => $row['serviceId'].'|'.$row['name'])
            ->map(fn ($rows) => [...$rows->first(), 'lines' => (int) $rows->sum('lines'),
                'recordedCharges' => round((float) $rows->sum('recordedCharges'), 2)])
            ->sortByDesc('recordedCharges')->take(20)->values()->all();

        return [
            'financial' => [
                'recordedSpecialServiceCharges' => round($quoted + (float) $v3Amount, 2),
                'recordedCompletedServiceCharges' => round($completed + (float) $v3CompletedAmount, 2),
                'itemizedChargeTotal' => $itemTotals,
                'lineItemReconciliationDifference' => round($itemizedLineTotal - $itemTotals, 2),
                'unitemizedLineCount' => (clone $lines)->whereDoesntHave('items')->count(),
            ],
            'specialServices' => [
                'lines' => (int) CleaningBookingSpecialService::query()->count() + $v3Count,
                'completedLines' => (int) CleaningBookingSpecialService::query()
                    ->where('execution_status', 'completed')->count() + $v3CompletedCount,
                'byService' => $catalogLines,
            ],
            'workerOpportunities' => [
                'lookbackDays' => max(1, (int) config('cleaning_specialist_planning.fairness_lookback_days', 30)),
                'availableWorkers' => count($workerIds),
                'recentSpecialServiceWorkByWorker' => $workers,
                'definition' => 'Worker-specific special-service qualifications are not required. Standard account, scheduling, and financial rules still apply. Recorded notifications count unique worker/booking offers; confirmed assignments are counted separately.',
            ],
            'equipment' => [
                'assets' => array_sum($assetStatuses),
                'assetStatuses' => $assetStatuses,
                'reservationStatuses' => $statusGroups,
                'reservationCount' => array_sum($statusGroups),
                'pendingAdministrativeReturns' => (int) (($statusGroups['return_pending_confirmation'] ?? 0) + ($statusGroups['failure_pending_confirmation'] ?? 0)),
                'maintenanceOrBrokenAssets' => (int) (($assetStatuses['maintenance'] ?? 0) + ($assetStatuses['broken'] ?? 0)),
                'maintenanceAssets' => CleaningSpecialServiceEquipment::query()
                    ->whereIn('status', ['maintenance', 'broken'])
                    ->orderBy('id')->limit(50)
                    ->get(['id', 'name', 'asset_code', 'status', 'last_handed_over_at', 'last_returned_at'])
                    ->map(fn ($asset): array => [
                        'name' => (string) $asset->name,
                        'assetCode' => (string) ($asset->asset_code ?? ''),
                        'status' => (string) $asset->status,
                        'lastReturnedAt' => $asset->last_returned_at?->toDateTimeString(),
                    ])->all(),
            ],
        ];
    }

    /**
     * Count recorded worker notifications rather than treating acceptance as an invitation.
     * Each worker/booking is counted once, including retried dispatches.
     *
     * @param \Illuminate\Support\Collection<int,Worker> $workers
     * @return array<int,int>
     */
    private function recordedSpecialServiceOffers(\Illuminate\Support\Collection $workers, int $days): array
    {
        $userToWorker = $workers->filter(fn ($worker): bool => (int) $worker->user_id > 0)
            ->mapWithKeys(fn ($worker): array => [(int) $worker->user_id => (int) $worker->id])
            ->all();
        if ($userToWorker === []) {
            return [];
        }

        $notifications = DB::table('notifications')
            ->where('type', NewOrderRequestNotification::class)
            ->whereIn('notifiable_type', array_unique([User::class, (new User())->getMorphClass()]))
            ->whereIn('notifiable_id', array_keys($userToWorker))
            ->where('created_at', '>=', now()->subDays($days))
            ->get(['notifiable_id', 'data']);

        $candidates = [];
        foreach ($notifications as $notification) {
            $payload = json_decode((string) $notification->data, true);
            $bookingId = (int) ($payload['bookingId'] ?? $payload['orderId'] ?? 0);
            $workerId = $userToWorker[(int) $notification->notifiable_id] ?? null;
            if ($workerId !== null && $bookingId > 0) {
                $candidates[$bookingId][$workerId] = true;
            }
        }

        if ($candidates === []) {
            return [];
        }

        $specialBookingIds = DB::table('cleaning_booking_special_services')
            ->whereIn('cleaning_booking_id', array_keys($candidates))
            ->select('cleaning_booking_id')
            ->union(DB::table('cleaning_booking_sessions as s')
                ->join('cleaning_bookings as b', 'b.id', '=', 's.cleaning_booking_id')
                ->where('b.contract_version', 'v3')->where('s.status', '!=', 'superseded')
                ->where('s.special_services_total', '>', 0)
                ->whereIn('s.cleaning_booking_id', array_keys($candidates))
                ->select('s.cleaning_booking_id'))
            ->pluck('cleaning_booking_id')->unique()->all();

        $result = [];
        foreach ($specialBookingIds as $bookingId) {
            foreach (array_keys($candidates[(int) $bookingId] ?? []) as $workerId) {
                $result[$workerId] = ($result[$workerId] ?? 0) + 1;
            }
        }

        return $result;
    }
}
