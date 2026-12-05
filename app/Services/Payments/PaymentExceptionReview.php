<?php

declare(strict_types=1);

namespace App\Services\Payments;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Authorized, audited review of existing evidence. Never attach an unknown
 * transfer to a reservation or supply a manual "paid/refunded" decision.
 */
final readonly class PaymentExceptionReview
{
    public function __construct(private PaymentReconciliationService $reconciliation) {}

    public function review(string $kind, string $id, string $reference): array
    {
        $actor = auth()->user();
        abort_unless($actor !== null && ($actor->hasAnyRole(['admin', 'Super Admin'])
            || ($actor->can('platform_finance.view') && $actor->can('platform_finance.update'))), 403);
        $reference = mb_trim($reference);
        if (mb_strlen($reference) < 3 || mb_strlen($reference) > 120
            || preg_match('/[\x00-\x1f\x7f]/u', $reference) !== 0) {
            throw ValidationException::withMessages(['reviewReference' => ['A short finance case reference is required.']]);
        }
        $table = match ($kind) {
            'transaction' => 'customer_payment_provider_transactions',
            'refund' => 'customer_payment_refunds',
            'delivery_checkout' => 'customer_payment_checkouts',
            default => throw ValidationException::withMessages(['reviewReference' => ['Unknown review case.']]),
        };

        return DB::transaction(function () use ($actor, $kind, $id, $reference, $table): array {
            // Do not lock the observation before the checkout: match() owns
            // the established checkout -> attempt -> refund -> evidence order.
            $case = DB::table($table)->where('id', $id)->first();
            abort_if($case === null, 404);
            if ($kind === 'delivery_checkout') {
                abort_unless(in_array($case->section, ['restaurant', 'supermarket'], true)
                    && $case->exception_code === 'DELIVERY_CANCELLATION_REFUND_REVIEW', 409);
                // Preserve the financial review flag. Existing refund/provider
                // evidence may be inspected but no refund liability is inferred.
                $result = [
                    'kind' => $kind, 'caseId' => $id, 'before' => $case->state,
                    'after' => $case->state, 'exceptionCode' => $case->exception_code, 'resolved' => false,
                    'refundEvidence' => DB::table('customer_payment_refunds')->where('checkout_id', $id)->select('state')->selectRaw('COUNT(*) AS count')->groupBy('state')->pluck('count', 'state')->all(),
                ];
                activity('customer_payment_reconciliation')->causedBy($actor)
                    ->withProperties($result + ['financeReference' => $reference])->log('delivery_refund_exception_reviewed');
                return $result;
            }
            $before = $case->state;
            if ($kind === 'transaction') {
                $this->reconciliation->match($case->provider_account, (int) $case->tran_id);
            } elseif ($case->provider_account !== null && $case->provider_tran_id !== null) {
                // Only an already bound transaction identity can be rechecked.
                $this->reconciliation->match($case->provider_account, (int) $case->provider_tran_id);
            }
            $after = DB::table($table)->where('id', $id)->first();
            $result = [
                'kind' => $kind, 'caseId' => $id, 'before' => $before,
                'after' => $after->state, 'exceptionCode' => $after->exception_code,
                'resolved' => in_array($after->state, ['matched', 'confirmed'], true),
            ];
            activity('customer_payment_reconciliation')
                ->causedBy($actor)
                ->withProperties($result + ['financeReference' => $reference])
                ->log('recorded_payment_evidence_reviewed');

            return $result;
        }, 3);
    }
}
