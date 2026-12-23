<?php

declare(strict_types=1);

use App\Enums\UserModuleType;
use App\Models\CleaningDepositTransaction;
use App\Models\CleaningWorkerDeposit;
use App\Models\User;
use App\Models\Worker;
use Modules\Cleaning\Services\CleaningWorkerBulkDebtSettlement;

function bulkDebtWorker(string $debt): Worker
{
    $user = User::factory()->create(['module_type' => UserModuleType::CleaningWorker]);
    $worker = Worker::factory()->create(['user_id' => $user->id, 'trust_score' => 100]);
    CleaningWorkerDeposit::query()->create([
        'worker_id' => $worker->id, 'current_balance' => 0, 'debt_balance' => $debt,
        'deposited_total' => 0, 'withdrawn_total' => 0, 'admin_revenue_withdrawn_total' => 0,
        'minimum_required' => 0, 'max_negative_balance' => 50000, 'is_active' => true,
    ]);
    return $worker;
}

it('settles only reviewed cleaning workers and records each ledger entry', function (): void {
    $admin = User::factory()->create();
    $first = bulkDebtWorker('100.00');
    $second = bulkDebtWorker('250.00');
    $other = bulkDebtWorker('90.00');
    $count = app(CleaningWorkerBulkDebtSettlement::class)->settle([
        $first->id => '100.00', $second->id => '250.00',
    ], $admin->id);

    expect($count)->toBe(2)
        ->and($first->fresh('deposit')->deposit->debt_balance)->toBe('0.00')
        ->and($second->fresh('deposit')->deposit->debt_balance)->toBe('0.00')
        ->and($other->fresh('deposit')->deposit->debt_balance)->toBe('90.00')
        ->and(CleaningDepositTransaction::query()->where('type', 'settlement')
            ->where('created_by_admin_id', $admin->id)->count())->toBe(2);
});

it('rejects a changed balance without settling any selected worker', function (): void {
    $admin = User::factory()->create();
    $first = bulkDebtWorker('100.00');
    $second = bulkDebtWorker('250.00');
    try {
        app(CleaningWorkerBulkDebtSettlement::class)->settle([
            $first->id => '100.00', $second->id => '200.00',
        ], $admin->id);
        $this->fail('Expected stale balance to be rejected.');
    } catch (InvalidArgumentException) {
        expect($first->fresh('deposit')->deposit->debt_balance)->toBe('100.00')
            ->and($second->fresh('deposit')->deposit->debt_balance)->toBe('250.00')
            ->and(CleaningDepositTransaction::query()->where('type', 'settlement')->count())->toBe(0);
    }
});
