<?php

declare(strict_types=1);

namespace Modules\Delivery\Services;

use App\Services\Payments\ShamCashAmount;
use Illuminate\Support\Facades\DB;
use Modules\Delivery\Models\DeliveryCompany;
use Modules\Delivery\Models\DeliveryFinancialAccount;
use Modules\Delivery\Models\DeliveryFinancialTransaction;
use Modules\Delivery\Models\DeliveryOrder;

/** Read-only evidence; no repricing, balance repair, or refund approval. */
final class DeliveryReconciliationService
{
    public function scan(?DeliveryCompany $company = null, int $sampleLimit = 50, ?string $currency = null, ?string $issue = null): array
    {
        $sampleLimit = max(1, min(200, $sampleLimit));
        $counts = [];
        $samples = [];
        if ($issue !== null && ! in_array($issue, self::issueCodes(), true)) {
            throw new \InvalidArgumentException('Unknown reconciliation issue.');
        }
        $record = function (string $code, string $kind, int|string $id) use (&$counts, &$samples, $sampleLimit, $issue): void {
            if ($issue !== null && $issue !== $code) {
                return;
            }
            $counts[$code] = ($counts[$code] ?? 0) + 1;
            if (count($samples) < $sampleLimit) {
                $samples[] = ['code' => $code, 'kind' => $kind, 'id' => $id];
            }
        };
        $orders = DeliveryOrder::query()->when($company, fn ($query) => $query->where('company_id', $company->id))
            ->when($currency !== null, fn ($query) => $query->where('currency', $currency));
        (clone $orders)->where('status', 'completed')->where('delivery_fee', '>', 0)->chunkById(200, function ($rows) use ($record): void {
            $fees = DeliveryFinancialTransaction::query()->where('transaction_type', 'order_fee_debit')
                ->where('reference_type', DeliveryOrder::class)->whereIn('reference_id', $rows->pluck('id'))
                ->with('account')->get()->groupBy('reference_id');
            foreach ($rows as $order) {
                $postings = $fees->get($order->id, collect());
                if ($postings->isEmpty()) {
                    $record('missing_fee', 'order', $order->id);
                }
                if ($postings->count() > 1) {
                    $record('duplicate_fee', 'order', $order->id);
                }
                foreach ($postings as $fee) {
                    if ($fee->account?->owner_type !== DeliveryCompany::class || (int) $fee->account?->owner_id !== (int) $order->company_id
                        || $fee->account?->currency !== $order->currency || $fee->direction !== 'debit'
                        || self::minor((string) $fee->amount) !== self::minor((string) $order->delivery_fee)) {
                        $record('fee_mismatch', 'order', $order->id);
                    }
                }
            }
        });
        $accounts = DeliveryFinancialAccount::query()->where('owner_type', DeliveryCompany::class)
            ->when($company, fn ($q) => $q->where('owner_id', $company->id))
            ->when($currency !== null, fn ($q) => $q->where('currency', $currency));
        foreach ($accounts->cursor() as $account) {
            $prior = null;
            foreach ($account->transactions()->orderBy('id')->cursor() as $transaction) {
                $before = self::minor((string) $transaction->balance_before);
                $after = self::minor((string) $transaction->balance_after);
                $amount = self::minor((string) $transaction->amount);
                if (($prior !== null && $prior !== $before)
                    || ! in_array($transaction->direction, ['credit', 'debit'], true)
                    || $after !== $before + ($transaction->direction === 'debit' ? $amount : -$amount)) {
                    $record('balance_chain', 'transaction', $transaction->id);
                }
                if ($transaction->transaction_type === 'collection_credit' && $transaction->settlement_evidence_key === null) {
                    $record('legacy_collection_evidence_missing', 'transaction', $transaction->id);
                }
                $prior = $after;
            }
            // The first persisted balance is the historical opening balance.
            if ($prior !== null && $prior !== self::minor((string) $account->current_balance)) {
                $record('account_balance', 'account', $account->id);
            }
            $overLimit = self::minor((string) $account->financial_limit) > 0
                && self::minor((string) $account->current_balance) >= self::minor((string) $account->financial_limit);
            if ($overLimit !== ($account->is_suspended && $account->suspension_reason === 'financial')) {
                $record('limit_restriction_mismatch', 'account', $account->id);
            }
        }
        // Use the immutable consumed checkout quote, not today's delivery tariff.
        (clone $orders)->whereIn('source_type', ['restaurant_order', 'supermarket_order'])->with('source')->chunkById(200, function ($rows) use ($record): void {
            // Batch immutable payment evidence for the bounded order chunk.
            // Keep the original ownership/section/consumed-order validation
            // below; a matching checkout ID by itself is never proof.
            $checkoutIds = $rows->map(fn ($order) => $order->source?->payment_checkout_id)->filter()->unique()->values();
            $checkouts = DB::table('customer_payment_checkouts')->whereIn('id', $checkoutIds)
                ->get(['id', 'quote_id', 'section', 'user_id', 'exception_code'])->keyBy('id');
            $quotes = DB::table('commerce_checkout_quotes')->whereIn('id', $checkouts->pluck('quote_id')->unique()->values())
                ->get(['id', 'section', 'user_id', 'consumed_order_id', 'amounts'])->keyBy('id');
            $unresolvedRefunds = DB::table('customer_payment_refunds')->whereIn('checkout_id', $checkouts->keys())
                ->whereIn('state', ['unknown', 'review_required', 'submitted'])->distinct()->pluck('checkout_id')->flip();
            foreach ($rows as $order) {
                $source = $order->source;
                if (! $source) {
                    $record('missing_source', 'order', $order->id);
                    continue;
                }
                if ($source->payment_checkout_id === null) {
                    continue; // historic, not assumed paid or unpaid
                }
                $checkout = $checkouts->get($source->payment_checkout_id);
                $section = $order->source_type === 'restaurant_order' ? 'restaurant' : 'supermarket';
                $customerId = $section === 'restaurant' ? $source->user_id : $source->customer_id;
                $quote = $checkout ? $quotes->get($checkout->quote_id) : null;
                if (! $checkout || $checkout->section !== $section || (int) $checkout->user_id !== (int) $customerId
                    || ! $quote || $quote->section !== $section || (int) $quote->user_id !== (int) $customerId
                    || (int) $quote->consumed_order_id !== (int) $source->id) {
                    $record('quote_evidence_missing', 'order', $order->id);
                } else {
                    $amounts = json_decode((string) $quote->amounts, true);
                    $quoted = $amounts['deliveryFee'] ?? null;
                    // Historical quotes may encode a JSON number; convert its
                    // decimal representation to the canonical two-place format.
                    try {
                        $matches = is_numeric($quoted) && self::minor((string) $quoted) === self::minor((string) $order->delivery_fee);
                    } catch (\InvalidArgumentException) {
                        $matches = false;
                    }
                    if (! $matches) {
                        $record('quote_fee_mismatch', 'order', $order->id);
                    }
                }
                if ($checkout?->exception_code === 'DELIVERY_CANCELLATION_REFUND_REVIEW') {
                    $record('refund_review', 'order', $order->id);
                } elseif ($checkout && $unresolvedRefunds->has($checkout->id)) {
                    $record('refund_unresolved', 'order', $order->id);
                }
            }
        });
        // A legacy driver restriction has no currency attribution.
        if ($currency === null) {
            foreach (\Modules\Delivery\Models\DeliveryDriver::query()->when($company, fn ($q) => $q->where('company_id', $company->id))
                ->where('is_suspended', true)->where('suspension_reason', 'financial')->select('id')->cursor() as $driver) {
                $record('legacy_driver_financial_hold', 'driver', $driver->id);
            }
        }
        ksort($counts);
        return ['counts' => $counts, 'samples' => $samples, 'total' => array_sum($counts), 'sampleLimit' => $sampleLimit,
            'scope' => ['company_id' => $company?->id, 'currency' => $currency, 'issue' => $issue],
            'asOf' => now()->toIso8601String()];
    }

    public static function issueCodes(): array
    {
        return ['missing_fee', 'duplicate_fee', 'fee_mismatch', 'balance_chain', 'account_balance',
            'limit_restriction_mismatch', 'missing_source', 'quote_evidence_missing', 'quote_fee_mismatch',
            'refund_review', 'refund_unresolved', 'legacy_driver_financial_hold', 'legacy_collection_evidence_missing'];
    }

    private static function minor(string $value): int
    {
        $negative = str_starts_with($value, '-');
        $amount = ShamCashAmount::minorUnits(ltrim($value, '-'));
        return $negative ? -$amount : $amount;
    }
}
