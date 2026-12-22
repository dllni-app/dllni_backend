<?php

declare(strict_types=1);

namespace Tests\Feature\Fines;

use App\Services\Fines\CustomerFineService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class CustomerFineServiceTest extends TestCase
{
    private CustomerFineService $fines;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('fcm_token')->nullable();
        });
        Schema::create('commerce_checkout_quotes', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->unsignedBigInteger('user_id');
            $t->string('section');
            $t->text('amounts');
            $t->unsignedBigInteger('consumed_order_id')->nullable();
        });
        (require database_path('migrations/2026_12_19_120000_create_customer_fines.php'))->up();
        DB::table('users')->insert([['id' => 1], ['id' => 2]]);
        $this->fines = app(CustomerFineService::class);
    }

    private function fine(int $user, string $incident, string $amount, string $time): int
    {
        return DB::table('customer_fines')->insertGetId(['user_id' => $user, 'section' => 'cleaning',
            'order_id' => '15', 'incident_key' => $incident, 'reason' => 'سبب', 'description' => 'شرح',
            'amount' => $amount, 'source' => 'manual', 'status' => 'due', 'deferrals' => 0,
            'created_at' => $time, 'updated_at' => $time]);
    }

    private function quoteId(string $id, int $user = 1): void
    {
        DB::table('commerce_checkout_quotes')->insert(['id' => $id, 'user_id' => $user, 'section' => 'restaurant', 'amounts' => json_encode(['total' => '40000.00'])]);
    }

    public function test_oldest_fine_is_collected_once_and_next_keeps_its_deferrals(): void
    {
        $old = $this->fine(1, 'old', '10000.00', '2026-01-01 00:00:00');
        $next = $this->fine(1, 'next', '15000.00', '2026-01-01 00:00:00');
        $this->quoteId('q1');
        $review = $this->fines->quote(1, 'restaurant', 'q1', 'pay');
        self::assertSame($old, $review['fine']['id']);
        self::assertSame('40000.00', $review['orderAmount']);
        self::assertSame('10000.00', $review['amount']);
        self::assertSame('50000.00', $review['total']);
        DB::transaction(function () use ($review, $old) {
            self::assertSame('10000.00', $this->fines->reserve(1, 'restaurant', 'q1', 'checkout1', true, $review['token']));
            $allocation = $this->fines->finalize((object) ['id' => 'checkout1', 'section' => 'restaurant'], ['orderId' => 55]);
            self::assertSame((string) $old, $allocation['id']);
        });
        self::assertSame('paid', DB::table('customer_fines')->where('id', $old)->value('status'));
        self::assertSame($next, $this->fines->oldest(1)->id);
        self::assertSame(0, (int) $this->fines->oldest(1)->deferrals);
    }

    public function test_deferrals_are_consumed_only_after_successful_creation(): void
    {
        $id = $this->fine(1, 'a', '100.00', '2026-01-01 00:00:00');
        for ($i = 1; $i <= 3; $i++) {
            $q = 'q'.$i;
            $this->quoteId($q);
            $review = $this->fines->quote(1, 'restaurant', $q, 'defer');
            self::assertSame('40000.00', $review['total']);
            DB::transaction(function () use ($q, $review) {
                $this->fines->reserve(1, 'restaurant', $q, 'c'.$q, true, $review['token']);
                $this->fines->finalize((object) ['id' => 'c'.$q, 'section' => 'restaurant'], ['orderId' => 10]);
            });
            self::assertSame($i, (int) DB::table('customer_fines')->where('id', $id)->value('deferrals'));
        }
        $this->quoteId('q4');
        $this->expectException(ConflictHttpException::class);
        $this->fines->quote(1, 'restaurant', 'q4', 'defer');
    }

    public function test_release_does_not_consume_a_deferral(): void
    {
        $this->fine(1, 'a', '100.00', '2026-01-01 00:00:00');
        $this->quoteId('q');
        $review = $this->fines->quote(1, 'restaurant', 'q', 'defer');
        DB::transaction(function () use ($review) {
            $this->fines->reserve(1, 'restaurant', 'q', 'c', true, $review['token']);
            $this->fines->release('c');
        });
        self::assertSame(0, (int) $this->fines->oldest(1)->deferrals);
        self::assertNull($this->fines->oldest(1)->reserved_checkout_id);
    }

    public function test_stale_review_cannot_charge_a_changed_amount(): void
    {
        $id = $this->fine(1, 'a', '100.00', '2026-01-01 00:00:00');
        $this->quoteId('q');
        $review = $this->fines->quote(1, 'restaurant', 'q', 'pay');
        DB::table('customer_fines')->where('id', $id)->update(['amount' => '200.00']);
        $this->expectException(ConflictHttpException::class);
        DB::transaction(fn () => $this->fines->reserve(1, 'restaurant', 'q', 'c', true, $review['token']));
    }

    public function test_other_accounts_cannot_review_a_quote(): void
    {
        $this->quoteId('q', 2);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->fines->quote(1, 'restaurant', 'q', 'pay');
    }
    public function test_service_cancellation_restores_a_deferral_only_once(): void
    {
        $this->fine(1, 'a', '100.00', '2026-01-01 00:00:00');
        $this->quoteId('q');
        $review = $this->fines->quote(1, 'restaurant', 'q', 'defer');
        DB::transaction(function () use ($review) {
            $this->fines->reserve(1, 'restaurant', 'q', 'c', true, $review['token']);
            $this->fines->finalize((object) ['id' => 'c', 'section' => 'restaurant'], ['orderId' => 10]);
        });
        self::assertSame(1, (int) $this->fines->oldest(1)->deferrals);
        DB::transaction(fn () => $this->fines->restoreDeferral('restaurant', 10));
        DB::transaction(fn () => $this->fines->restoreDeferral('restaurant', 10));
        self::assertSame(0, (int) $this->fines->oldest(1)->deferrals);
    }

    public function test_manual_decision_cannot_modify_reserved_fine(): void
    {
        $id = $this->fine(1, 'a', '100.00', '2026-01-01 00:00:00');
        $this->quoteId('q');
        $review = $this->fines->quote(1, 'restaurant', 'q', 'pay');
        DB::transaction(fn () => $this->fines->reserve(1, 'restaurant', 'q', 'c', true, $review['token']));
        $this->expectException(ConflictHttpException::class);
        $this->fines->decide($id, 2, 'exempt', 'review');
    }
    public function test_automatic_cancellation_respects_grace_and_is_idempotent(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('order_type');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamp('preparing_at')->nullable();
        });
        DB::table('orders')->insert(['id' => 15, 'user_id' => 1, 'order_type' => 'pickup', 'accepted_at' => now()]);
        DB::table('customer_fine_rules')->insert([
            'section' => 'restaurant', 'order_type' => 'pickup', 'code' => 'cancel_accepted',
            'name' => 'إلغاء', 'description' => 'بعد القبول', 'amount' => '100.00',
            'mode' => 'automatic', 'active' => true, 'version' => 1,
            'conditions' => json_encode(['verifiedCancellationOnly' => true, 'graceMinutes' => 5]),
        ]);
        $this->fines->cancellation(1, 'restaurant', 15, 'accepted');
        self::assertSame(0, DB::table('customer_fines')->count());
        DB::table('orders')->where('id', 15)->update(['accepted_at' => now()->subMinutes(10)]);
        $this->fines->cancellation(1, 'restaurant', 15, 'accepted');
        $this->fines->cancellation(1, 'restaurant', 15, 'accepted');
        self::assertSame(1, DB::table('customer_fines')->count());
        self::assertSame('automatic', DB::table('customer_fines')->value('source'));
    }


    public function test_manual_rule_cannot_be_applied_to_another_order_type(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('order_type');
        });
        DB::table('orders')->insert(['id' => 15, 'user_id' => 1, 'order_type' => 'delivery']);
        $rule = DB::table('customer_fine_rules')->insertGetId([
            'section' => 'restaurant', 'order_type' => 'pickup', 'code' => 'pickup_missed',
            'name' => 'test', 'description' => 'test', 'amount' => '100.00',
            'mode' => 'manual', 'active' => true, 'version' => 1,
        ]);
        $this->expectException(ConflictHttpException::class);
        $this->fines->imposeRule(1, 'restaurant', '15', $rule, 2, null);
    }

    public function test_cleaning_daily_deferral_is_restored_only_after_all_service_cancellations(): void
    {
        $this->fine(1, 'cleaning:15:cancel', '100.00', '2026-01-01 00:00:00');
        Schema::create('cleaning_booking_quotes', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('cleaning_booking_id')->nullable();
            $t->string('contract_version');
            $t->text('snapshot');
        });
        Schema::create('cleaning_bookings', function (Blueprint $t) {
            $t->id();
            $t->string('status');
            $t->string('cancelled_by_role')->nullable();
        });
        DB::table('cleaning_booking_quotes')->insert([
            'id' => 'cleaning-q', 'customer_id' => 1, 'contract_version' => 'v3',
            'snapshot' => json_encode(['snapshot' => ['totalWithAdditionalWorkerFees' => '400.00']]),
        ]);
        $review = $this->fines->quote(1, 'cleaning', 'cleaning-q', 'defer');
        self::assertSame('400.00', $review['total']);
        DB::transaction(function () use ($review) {
            $this->fines->reserve(1, 'cleaning', 'cleaning-q', 'cleaning-c', true, $review['token']);
            $this->fines->finalize((object) ['id' => 'cleaning-c', 'section' => 'cleaning'], [
                'bookingId' => 21, 'bookings' => [['bookingId' => 21], ['bookingId' => 22]],
            ]);
        });
        DB::table('cleaning_bookings')->insert([
            ['id' => 21, 'status' => 'cancelled', 'cancelled_by_role' => 'system'],
            ['id' => 22, 'status' => 'pending', 'cancelled_by_role' => null],
        ]);
        DB::transaction(fn () => $this->fines->restoreDeferral('cleaning', 21));
        self::assertSame(1, (int) $this->fines->oldest(1)->deferrals);
        DB::table('cleaning_bookings')->where('id', 22)->update(['status' => 'cancelled', 'cancelled_by_role' => 'worker']);
        DB::transaction(fn () => $this->fines->restoreDeferral('cleaning', 22));
        DB::transaction(fn () => $this->fines->restoreDeferral('cleaning', 21));
        self::assertSame(0, (int) $this->fines->oldest(1)->deferrals);
    }
}
