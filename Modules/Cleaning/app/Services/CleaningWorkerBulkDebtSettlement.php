<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Enums\UserModuleType;
use App\Models\CleaningWorkerDeposit;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CleaningWorkerBulkDebtSettlement
{
    public function __construct(private readonly DepositService $deposits) {}

    public static function workers(): Builder
    {
        return Worker::query()
            ->whereHas('user', fn (Builder $user) => $user->where('module_type', UserModuleType::CleaningWorker))
            ->whereDoesntHave('user.roles', fn (Builder $roles) => $roles->where('name', SupervisedTeamService::ROLE))
            ->whereHas('deposit', fn (Builder $account) => $account->where('debt_balance', '>', 0));
    }

    /** @param array<int, string> $reviewedBalances */
    public function settle(array $reviewedBalances, int $adminId): int
    {
        if ($reviewedBalances === [] || count($reviewedBalances) > 100 || $adminId <= 0) {
            throw new InvalidArgumentException('Invalid settlement selection.');
        }
        $ids = array_keys($reviewedBalances);
        sort($ids, SORT_NUMERIC);

        return DB::transaction(function () use ($reviewedBalances, $ids, $adminId): int {
            $workers = self::workers()->whereKey($ids)->orderBy('id')->get()->keyBy('id');
            if ($workers->count() !== count($ids)) {
                throw new InvalidArgumentException('تغيرت قائمة الأرصدة. أعد مراجعتها.');
            }
            $accounts = CleaningWorkerDeposit::query()->whereIn('worker_id', $ids)
                ->orderBy('worker_id')->lockForUpdate()->get()->keyBy('worker_id');
            foreach ($ids as $id) {
                $actual = $accounts->get($id)?->debt_balance;
                if (! is_string($actual) || $actual !== $reviewedBalances[$id] || (float) $actual <= 0) {
                    throw new InvalidArgumentException('تغير أحد الأرصدة. أعد مراجعة القائمة قبل التسديد.');
                }
            }
            foreach ($ids as $id) {
                $this->deposits->recordSettlement(
                    $workers->get($id), (float) $reviewedBalances[$id],
                    'admin_full_debt_settlement', 'تسديد جماعي بواسطة الإدارة', $adminId,
                );
            }
            return count($ids);
        }, 3);
    }
}
