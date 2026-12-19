<?php

declare(strict_types=1);

namespace App\Services\Fines;

use App\Services\Payments\ShamCashAmount;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** All mutations run under the customer row lock, before any fine row lock. */
final class CustomerFineService
{
    public function lockCustomer(int $userId): void
    {
        abort_if(DB::transactionLevel() === 0, 500, 'FINE_TRANSACTION_REQUIRED');
        abort_unless(DB::table('users')->where('id', $userId)->lockForUpdate()->first(), 404);
    }

    public function oldest(int $userId, bool $lock = false): ?object
    {
        $query = DB::table('customer_fines')->where('user_id', $userId)
            ->where('status', 'due')->orderBy('created_at')->orderBy('id');
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function summary(int $userId): array
    {
        $query = DB::table('customer_fines')->where('user_id', $userId)->where('status', 'due');
        $fine = $this->oldest($userId);
        return ['count' => (clone $query)->count(), 'total' => ShamCashAmount::normalize((string) $query->sum('amount')),
            'oldest' => $fine ? $this->publicFine($fine) : null];
    }

    public function publicFine(object $fine): array
    {
        return ['id' => (int) $fine->id, 'section' => $fine->section, 'orderId' => $fine->order_id,
            'reason' => $fine->reason, 'description' => $fine->description,
            'amount' => ShamCashAmount::normalize((string) $fine->amount), 'status' => $fine->status,
            'remainingDeferrals' => max(0, 3 - (int) $fine->deferrals),
            'pending' => $fine->reserved_checkout_id !== null, 'createdAt' => $fine->created_at,
            'paidAt' => $fine->paid_at, 'collectionSection' => $fine->collection_section,
            'collectionOrderId' => $fine->collection_order_id, 'paymentMethod' => $fine->payment_method,
            'receiptReference' => $fine->receipt_reference];
    }

    public function quote(int $userId, string $section, string $quoteId, string $decision): array
    {
        if (! in_array($section, ['restaurant', 'supermarket', 'cleaning'], true)
            || ! in_array($decision, ['pay', 'defer'], true)) {
            throw new ConflictHttpException('FINE_INVALID_DECISION');
        }
        return DB::transaction(function () use ($userId, $section, $quoteId, $decision) {
            $this->lockCustomer($userId);
            $table = $section === 'cleaning' ? 'cleaning_booking_quotes' : 'commerce_checkout_quotes';
            $owner = $section === 'cleaning' ? 'customer_id' : 'user_id';
            $query = DB::table($table)->where('id', $quoteId)->where($owner, $userId);
            if ($section !== 'cleaning') {
                $query->where('section', $section)->whereNull('consumed_order_id');
            } else {
                $query->whereNull('cleaning_booking_id')->where('contract_version', 'v3');
            }
            $orderQuote = $query->lockForUpdate()->first();
            abort_unless($orderQuote, 409, 'FINE_QUOTE_UNAVAILABLE');
            $amounts = json_decode((string) ($section === 'cleaning' ? $orderQuote->snapshot : $orderQuote->amounts), true, 64, JSON_THROW_ON_ERROR);
            $base = $section === 'cleaning' ? ($amounts['snapshot']['totalWithAdditionalWorkerFees'] ?? null) : ($amounts['total'] ?? null);
            abort_if($base === null || ($section === 'cleaning' && isset($amounts['snapshot']['amendment'])), 409, 'FINE_QUOTE_UNAVAILABLE');
            $base = ShamCashAmount::normalize((string) $base);
            $fine = $this->oldest($userId, true);
            if ($fine && $fine->reserved_checkout_id !== null) {
                throw new ConflictHttpException('FINE_PAYMENT_PENDING');
            }
            if ($decision === 'defer' && (! $fine || (int) $fine->deferrals >= 3)) {
                throw new ConflictHttpException('FINE_DEFERRAL_UNAVAILABLE');
            }
            $existing = DB::table('customer_fine_quotes')->where('section', $section)->where('quote_id', $quoteId)->lockForUpdate()->first();
            if ($existing && $existing->state !== 'quoted') {
                throw new ConflictHttpException('FINE_QUOTE_ALREADY_USED');
            }
            $values = ['user_id' => $userId, 'section' => $section, 'quote_id' => $quoteId,
                'fine_id' => $fine->id ?? null, 'decision' => $decision,
                'amount' => $fine && $decision === 'pay' ? $fine->amount : '0.00',
                'deferrals' => $fine->deferrals ?? 0, 'updated_at' => now()];
            if ($existing) {
                DB::table('customer_fine_quotes')->where('id', $existing->id)->update($values);
            } else {
                DB::table('customer_fine_quotes')->insert($values + ['created_at' => now()]);
            }
            return ['fine' => $fine ? $this->publicFine($fine) : null, 'decision' => $decision,
                'amount' => ShamCashAmount::normalize((string) $values['amount']),
                'orderAmount' => $base, 'total' => bcadd($base, (string) $values['amount'], 2),
                'token' => $this->token($values)];
        }, 3);
    }

    /** Called after domain quote validation inside payment initiation. */
    private function token(array $values): string
    {
        return hash('sha256', json_encode([
            (int) $values['user_id'], (string) $values['section'], (string) $values['quote_id'],
            $values['fine_id'] === null ? null : (int) $values['fine_id'],
            (string) $values['decision'], ShamCashAmount::normalize((string) $values['amount']), (int) $values['deferrals'],
        ], JSON_THROW_ON_ERROR));
    }

    public function reserve(int $userId, string $section, string $quoteId, string $checkoutId, bool $initial, ?string $token): string
    {
        if (! $initial) {
            return '0.00';
        }
        $this->lockCustomer($userId);
        $fine = $this->oldest($userId, true);
        $quote = DB::table('customer_fine_quotes')->where('user_id', $userId)->where('section', $section)
            ->where('quote_id', $quoteId)->lockForUpdate()->first();
        if (! $fine && (! $quote || ($quote->fine_id === null && $quote->state === 'quoted'))) {
            return '0.00';
        }
        if (! $fine || ! $quote || $token === null || ! hash_equals($this->token((array) $quote), $token)
            || $quote->state !== 'quoted' || (int) $quote->fine_id !== (int) $fine->id
            || (int) $quote->deferrals !== (int) $fine->deferrals || $fine->reserved_checkout_id !== null
            || ($quote->decision === 'defer' && (int) $fine->deferrals >= 3)
            || ($quote->decision === 'pay' && ShamCashAmount::minorUnits((string) $quote->amount) !== ShamCashAmount::minorUnits((string) $fine->amount))) {
            throw new ConflictHttpException('FINE_QUOTE_CHANGED');
        }
        DB::table('customer_fines')->where('id', $fine->id)->update(['reserved_checkout_id' => $checkoutId, 'updated_at' => now()]);
        DB::table('customer_fine_quotes')->where('id', $quote->id)->update(['checkout_id' => $checkoutId, 'state' => 'reserved', 'updated_at' => now()]);
        return ShamCashAmount::normalize((string) $quote->amount);
    }

    /** Called only by a confirmed service-side cancellation, in its transaction. */
    public function restoreDeferral(string $section, int $orderId): void
    {
        abort_if(DB::transactionLevel() === 0, 500, 'FINE_TRANSACTION_REQUIRED');
        $quotes = DB::table('customer_fine_quotes')->where('section', $section)->where('decision', 'defer')
            ->where('state', 'completed')->whereNull('deferral_restored_at')
            ->whereJsonContains('collection_order_ids', $orderId)->get();
        foreach ($quotes as $quote) {
            if ($section === 'cleaning') {
                $ids = json_decode((string) $quote->collection_order_ids, true, 32, JSON_THROW_ON_ERROR);
                $cancelled = DB::table('cleaning_bookings')->whereIn('id', $ids)->where('status', 'cancelled')
                    ->whereIn('cancelled_by_role', ['system', 'worker', 'admin'])->count();
                if ($cancelled !== count($ids)) {
                    continue;
                }
            }
            $fine = DB::table('customer_fines')->where('id', $quote->fine_id)->lockForUpdate()->first();
            $quote = DB::table('customer_fine_quotes')->where('id', $quote->id)->lockForUpdate()->first();
            if ($quote->deferral_restored_at !== null) {
                continue;
            }
            if ($fine && $fine->status === 'due' && (int) $fine->deferrals > 0) {
                DB::table('customer_fines')->where('id', $fine->id)->update([
                    'deferrals' => (int) $fine->deferrals - 1, 'updated_at' => now(),
                ]);
                $this->audit((int) $fine->id, null, 'deferral_restored', ['deferrals' => (int) $fine->deferrals],
                    ['deferrals' => (int) $fine->deferrals - 1]);
            }
            DB::table('customer_fine_quotes')->where('id', $quote->id)->update([
                'deferral_restored_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function orderAmount(object $checkout): string
    {
        $fineAmount = DB::table('customer_fine_quotes')->where('checkout_id', $checkout->id)
            ->where('state', 'reserved')->where('decision', 'pay')->value('amount') ?? '0.00';
        $amount = bcsub((string) $checkout->amount, (string) $fineAmount, 2);
        return ShamCashAmount::normalize($amount);
    }

    public function finalize(object $checkout, array $receipt): ?array
    {
        $quote = DB::table('customer_fine_quotes')->where('checkout_id', $checkout->id)->first();
        if (! $quote) {
            return null;
        }
        $fine = DB::table('customer_fines')->where('id', $quote->fine_id)->lockForUpdate()->first();
        $quote = DB::table('customer_fine_quotes')->where('id', $quote->id)->lockForUpdate()->first();
        if (! $fine || $fine->reserved_checkout_id !== $checkout->id || $quote->state !== 'reserved') {
            throw new ConflictHttpException('FINE_RESERVATION_MISSING');
        }
        $orderId = $receipt['orderId'] ?? $receipt['bookingId'] ?? null;
        if ($orderId === null) {
            throw new ConflictHttpException('FINE_ORDER_RECEIPT_REQUIRED');
        }
        if ($quote->decision === 'defer') {
            if ((int) $fine->deferrals >= 3) {
                throw new ConflictHttpException('FINE_DEFERRAL_UNAVAILABLE');
            }
            $changes = ['deferrals' => (int) $fine->deferrals + 1, 'reserved_checkout_id' => null];
            $allocation = null;
        } else {
            $changes = ['status' => 'paid', 'reserved_checkout_id' => null, 'collection_section' => $checkout->section,
                'collection_order_id' => (string) $orderId, 'payment_method' => 'sham_cash',
                'receipt_reference' => $checkout->id, 'paid_at' => now()];
            $allocation = ['type' => 'customer_fine', 'id' => (string) $fine->id, 'amount' => (string) $quote->amount];
        }
        DB::table('customer_fines')->where('id', $fine->id)->update($changes + ['updated_at' => now()]);
        $orderIds = isset($receipt['bookings']) && is_array($receipt['bookings'])
            ? array_map(fn ($row) => (int) $row['bookingId'], $receipt['bookings']) : [(int) $orderId];
        DB::table('customer_fine_quotes')->where('id', $quote->id)->update([
            'state' => 'completed', 'collection_order_ids' => json_encode($orderIds, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
        $this->audit((int) $fine->id, null, $quote->decision === 'pay' ? 'collected' : 'deferred', null, $changes);
        return $allocation;
    }

    public function release(string $checkoutId): void
    {
        $quote = DB::table('customer_fine_quotes')->where('checkout_id', $checkoutId)->where('state', 'reserved')->first();
        if (! $quote) {
            return;
        }
        DB::table('customer_fines')->where('id', $quote->fine_id)->lockForUpdate()->first();
        $quote = DB::table('customer_fine_quotes')->where('id', $quote->id)->lockForUpdate()->first();
        DB::table('customer_fines')->where('id', $quote->fine_id)->where('reserved_checkout_id', $checkoutId)
            ->update(['reserved_checkout_id' => null, 'updated_at' => now()]);
        DB::table('customer_fine_quotes')->where('id', $quote->id)->update(['state' => 'released', 'updated_at' => now()]);
    }

    public function assertDirectOrderAllowed(int $userId): void
    {
        if ($this->oldest($userId)) {
            throw new ConflictHttpException('FINE_REVIEW_REQUIRED');
        }
    }

    public function decide(int $id, int $actorId, string $action, string $reason, ?string $reference = null, ?string $amount = null, ?string $newReason = null, ?string $description = null): void
    {
        if (trim($reason) === '') {
            throw new ConflictHttpException('FINE_REASON_REQUIRED');
        }
        $candidate = DB::table('customer_fines')->where('id', $id)->first();
        abort_unless($candidate, 404);
        DB::transaction(function () use ($id, $actorId, $action, $reason, $reference, $amount, $candidate, $newReason, $description) {
            $this->lockCustomer((int) $candidate->user_id);
            $fine = DB::table('customer_fines')->where('id', $id)->lockForUpdate()->first();
            if ($fine->status !== 'due' || $fine->reserved_checkout_id !== null) {
                throw new ConflictHttpException('FINE_NOT_EDITABLE');
            }
            $changes = match ($action) {
                'cancel', 'exempt' => ['status' => $action === 'cancel' ? 'cancelled' : 'exempt'],
                'edit' => ['amount' => $amount === null ? $fine->amount : (ShamCashAmount::minorUnits($amount) > 0
                    ? ShamCashAmount::normalize($amount) : throw new ConflictHttpException('FINE_INVALID'))],
                'manual_payment' => ['status' => 'paid', 'payment_method' => 'manual',
                    'receipt_reference' => $reference && trim($reference) !== '' ? $reference : throw new ConflictHttpException('FINE_RECEIPT_REQUIRED'),
                    'paid_at' => now()],
                default => throw new ConflictHttpException('FINE_INVALID'),
            };
            if ($action === 'edit') {
                if ($newReason !== null && trim($newReason) !== '') { $changes['reason'] = $newReason; }
                if ($description !== null && trim($description) !== '') { $changes['description'] = $description; }
            }
            if ($action === 'manual_payment' && DB::table('customer_fines')->where('receipt_reference', $reference)->exists()) {
                throw new ConflictHttpException('FINE_RECEIPT_ALREADY_USED');
            }
            DB::table('customer_fines')->where('id', $id)->update($changes + ['updated_at' => now()]);
            $this->audit($id, $actorId, $action, (array) $fine, $changes, $reason);
        }, 3);
    }

    public static function suggestions(): array
    {
        return [
            'cleaning' => [
                'cancel_accepted' => 'إلغاء بعد قبول العامل',
                'cancel_started' => 'إلغاء بعد انطلاق العامل',
                'cancel_arrived' => 'إلغاء بعد الوصول',
                'cancel_scheduled' => 'إلغاء متأخر لجلسة مجدولة',
                'customer_absent' => 'غياب العميل عن الموعد',
                'entry_denied' => 'منع الدخول بعد الوصول',
                'wrong_address' => 'عنوان غير صحيح عطّل الزيارة',
                'place_mismatch' => 'اختلاف جوهري في وصف المكان',
            ],
            'restaurant' => [
                'cancel_accepted' => 'إلغاء بعد قبول المطعم',
                'cancel_preparing' => 'إلغاء أثناء التحضير',
                'cancel_ready' => 'إلغاء بعد الجاهزية',
                'pickup_missed' => 'عدم استلام الطلب',
                'delivery_refused' => 'رفض الاستلام',
                'contact_failed' => 'تعذّر التواصل عند الوصول',
                'wrong_address' => 'عنوان عطّل التسليم',
                'destination_changed' => 'تغيير الوجهة بعد الانطلاق',
                'abuse' => 'إساءة موثّقة لمقدّم الخدمة',
            ],
            'supermarket' => [
                'pickup_missed' => 'عدم استلام الطلب',
                'delivery_refused' => 'رفض الاستلام',
                'contact_failed' => 'تعذّر التواصل عند الوصول',
                'wrong_address' => 'عنوان عطّل التسليم',
                'destination_changed' => 'تغيير الوجهة بعد الانطلاق',
                'abuse' => 'إساءة موثّقة لمقدّم الخدمة',
            ],
        ];
    }

    public function imposeRule(int $userId, string $section, string $orderId, int $ruleId, int $actorId, ?string $evidence): int
    {
        $rule = DB::table('customer_fine_rules')->where('id', $ruleId)->where('section', $section)
            ->where('active', true)->whereIn('mode', ['manual', 'both'])
            ->where(function ($q) { $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()); })
            ->where(function ($q) { $q->whereNull('ends_at')->orWhere('ends_at', '>', now()); })->first();
        abort_unless($rule, 409, 'FINE_RULE_UNAVAILABLE');
        if ($rule->order_type !== 'order') {
            $matches = $section === 'restaurant' && DB::table('orders')->where('id', $orderId)
                ->where('user_id', $userId)->where('order_type', $rule->order_type)->exists();
            if (! $matches) {
                throw new ConflictHttpException('FINE_ORDER_TYPE_MISMATCH');
            }
        }
        $incident = str_starts_with($rule->code, 'cancel_') ? 'cancel' : $rule->code;
        return $this->impose($userId, $section, $orderId, $section.':'.$orderId.':'.$incident,
            $rule->name, $rule->description, (string) $rule->amount, $actorId, $rule, $evidence);
    }

    /** Only explicitly activated cancellation rules can produce automatic fines. */
    public function cancellation(int $userId, string $section, int $orderId, string $previousStatus): void
    {
        $allowed = ['restaurant' => ['accepted', 'preparing'], 'cleaning' => []];
        if (! in_array($previousStatus, $allowed[$section] ?? [], true)) {
            return;
        }
        $rule = DB::table('customer_fine_rules')->where('section', $section)->where('active', true)
            ->whereIn('mode', ['automatic', 'both'])->where('code', 'cancel_'.$previousStatus)
            ->where(function ($q) { $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()); })
            ->where(function ($q) { $q->whereNull('ends_at')->orWhere('ends_at', '>', now()); })
            ->orderByDesc('version')->first();
        if (! $rule) {
            return;
        }
        // The caller has locked the order and confirmed an actual customer cancellation.
        // Grace periods or ambiguous delivery responsibility require manual review.
        $conditions = json_decode((string) $rule->conditions, true) ?: [];
        if (($conditions['verifiedCancellationOnly'] ?? false) !== true) {
            return;
        }
        $order = DB::table('orders')->where('id', $orderId)->where('user_id', $userId)->first();
        if (! $order || ($rule->order_type !== 'order' && $rule->order_type !== $order->order_type)) {
            return;
        }
        $stageAt = $previousStatus === 'accepted' ? $order->accepted_at : $order->preparing_at;
        $grace = max(0, (int) ($conditions['graceMinutes'] ?? 0));
        if ($grace > 0 && ($stageAt === null || now()->lt(\Illuminate\Support\Carbon::parse($stageAt)->addMinutes($grace)))) {
            return;
        }
        $this->impose($userId, $section, (string) $orderId, $section.':'.$orderId.':cancel',
            $rule->name, $rule->description, (string) $rule->amount, null, $rule);
    }

    public function audit(?int $fineId, ?int $actorId, string $action, ?array $before, ?array $after, ?string $reason = null): void
    {
        DB::table('customer_fine_audits')->insert(['fine_id' => $fineId, 'actor_id' => $actorId, 'action' => $action,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'reason' => $reason, 'created_at' => now()]);
    }

    public function impose(int $userId, string $section, string $orderId, string $incident, string $reason,
        string $description, string $amount, ?int $actorId, ?object $rule = null, ?string $evidence = null): int
    {
        if (! in_array($section, ['restaurant', 'supermarket', 'cleaning'], true)
            || ShamCashAmount::minorUnits($amount) <= 0 || trim($reason) === '' || trim($description) === '') {
            throw new ConflictHttpException('FINE_INVALID');
        }
        return DB::transaction(function () use ($userId, $section, $orderId, $incident, $reason, $description, $amount, $actorId, $rule, $evidence) {
            $this->lockCustomer($userId);
            $table = match ($section) { 'restaurant' => 'orders', 'supermarket' => 'sm_orders', default => 'cleaning_bookings' };
            $owner = $section === 'restaurant' ? 'user_id' : ($section === 'supermarket' ? 'customer_id' : 'customer_id');
            abort_unless(DB::table($table)->where('id', $orderId)->where($owner, $userId)->exists(), 422, 'FINE_ORDER_OWNER_MISMATCH');
            $existing = DB::table('customer_fines')->where('incident_key', $incident)->first();
            if ($existing) {
                return (int) $existing->id;
            }
            $id = DB::table('customer_fines')->insertGetId(['user_id' => $userId, 'section' => $section,
                'order_id' => $orderId, 'incident_key' => $incident, 'rule_id' => $rule->id ?? null,
                'rule_version' => $rule->version ?? null, 'reason' => $reason, 'description' => $description,
                'amount' => $amount, 'evidence' => $evidence, 'source' => $actorId === null ? 'automatic' : 'manual', 'status' => 'due',
                'deferrals' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($id, $actorId, 'imposed', null, ['amount' => $amount, 'reason' => $reason], $evidence);
            DB::afterCommit(function () use ($userId, $id) {
                $user = \App\Models\User::find($userId);
                $user?->notify(new \App\Notifications\CustomerFineNotification($id));
            });
            return $id;
        }, 3);
    }
}
