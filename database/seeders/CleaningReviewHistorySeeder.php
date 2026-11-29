<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\WorkerCustomerRatingType;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerCustomerRating;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningBookingReviewService;
use Modules\Cleaning\Services\CleaningBookingSessionInteractionService;
use Modules\User\Services\UserCleaningOrderService;

/**
 * Connected demo history for the existing customer, cleaning workers and
 * supervisor. No wallet movements or synthetic operational approvals.
 */
final class CleaningReviewHistorySeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local') || DB::connection()->getDriverName() !== 'mysql'
            || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)) {
            return;
        }

        $source = CleaningBooking::query()->where('seed_reference', 'CLN-LINKED-001')->firstOrFail();
        $customer = User::query()->where('email', 'user@dllni.sy')->firstOrFail();
        $supervisor = User::query()->where('email', CleaningSupervisorSeeder::EMAIL)->firstOrFail();
        $workers = collect([
            'cleaning.worker@dllni.sy', 'cleaning.worker2@dllni.sy', 'cleaning.worker3@dllni.sy',
            'worker@dllni.sy', 'worker1@dllni.sy', 'worker2@dllni.sy', 'worker3@dllni.sy',
        ])
            ->map(fn (string $email) => Worker::query()->whereHas('user', fn ($q) => $q->where('email', $email))->firstOrFail())->all();

        DB::transaction(function () use ($source, $customer, $supervisor, $workers): void {
            // Distinct completed requests; a missing review is not a zero-star review.
            foreach ([
                ['SOLO-001', 12, [0], false, false, 5, 'تنظيف ممتاز والتزام بالموعد.'],
                ['SOLO-002', 8, [1], false, true, 4, 'العمل جيد.'],
                ['SOLO-003', 3, [0], false, false, null, null],
                ['TEAM-001', 10, [0, 1], false, false, 4, 'الفريق منظم والتواصل مع المشرف ممتاز.'],
                ['TEAM-002', 5, [0, 1], false, true, 3, 'الخدمة جيدة وتحتاج بعض التحسين.'],
                ['TEAM-003', 1, [0, 1], false, false, null, null],
                ['DAILY-001', 6, [0], true, true, 5, 'تنظيف دقيق.'],
                ['DAILY-002', 4, [0, 1], true, true, 5, 'تم إنجاز العمل بشكل ممتاز.'],
                ['DAILY-003', 2, [0, 1], true, true, 4, 'خدمة جيدة.'],
                ['SOLO-004', 7, [2], false, true, 4, 'تنظيف جيد واهتمام بالتفاصيل.'],
                ['SOLO-005', 6, [3], false, false, 5, 'ملتزم بالمواعيد.'],
                ['SOLO-006', 5, [4], false, false, 3, 'يحتاج العمل إلى بعض التحسين.'],
                ['SOLO-007', 4, [5], false, true, 4, 'تجربة جيدة.'],
                ['SOLO-008', 3, [6], false, false, 5, 'العمل ممتاز.'],
                ['TEAM-004', 4, [2, 3], false, false, 4, 'التنسيق مع المشرف جيد.'],
                ['TEAM-005', 3, [4, 5], false, true, 5, 'فريق متعاون.'],
                ['TEAM-006', 2, [5, 6], false, false, 3, 'نحتاج تحسين بعض التفاصيل في الخدمة.'],
            ] as [$suffix, $days, $indices, $v3, $hasSession, $rating, $comment]) {
                $number = 'CLN-REVIEW-QA-'.$suffix;
                // Stable references and no overwriting of a user's later QA actions.
                if (CleaningBooking::query()->where('seed_reference', $number)->exists()) {
                    continue;
                }
                $team = array_map(fn (int $i) => $workers[$i], $indices);
                $group = count($team) > 1;
                $start = now()->subDays($days)->setTime(9, 0);
                $finish = $start->copy()->addHours(2);
                $confirmed = $finish->copy()->addMinutes(10);
                $base = 100000 * count($team);
                $travel = 10000 * count($team);
                $margin = 10000 * count($team);

                $booking = $source->replicate(['booking_number', 'seed_reference']);
                $booking->forceFill([
                    'seed_reference' => $number, 'customer_id' => $customer->id,
                    'worker_id' => $group ? null : $team[0]->id, 'preferred_worker_id' => null,
                    'specific_worker_ids' => null, 'assignment_mode' => 'open_count',
                    'number_of_workers' => count($team), 'booking_kind' => $group ? 'supervised_team' : 'standard',
                    'contract_version' => $v3 ? 'v3' : 'v2',
                    'status' => 'completed', 'property_type' => 'apartment',
                    'supervised_state' => $group ? 'completed' : null,
                    'supervised_base_minutes' => $group ? 120 * count($team) : null,
                    'supervised_duration_minutes' => $group ? 120 : null,
                    'supervised_original_end_at' => $group ? $finish : null,
                    'supervised_scheduled_end_at' => $group ? $finish : null,
                    'scheduled_date' => $start->toDateString(), 'scheduled_time' => $start->format('H:i:s'),
                    'estimated_hours' => 2, 'total_hours' => 2,
                    'base_price' => $base, 'travel_fee' => $travel, 'admin_margin_amount' => $margin,
                    'addons_total' => 0, 'total_price' => $base + $travel + $margin,
                    'subtotal_before_discount' => $base + $travel + $margin,
                    'is_pricing_final' => ! $v3, 'work_started_at' => $start,
                    'work_finished_at' => $finish, 'customer_confirmed_at' => $confirmed,
                    'cancelled_at' => null,
                    // These V3 rows demonstrate read-side history only, not signed/admitted production execution.
                    'property_details' => array_merge((array) $source->property_details, [
                        'location_name' => 'منزل تجريبي - سجل التقييمات',
                        'qa_review_history' => true,
                        ...($v3 ? ['v3_admission_hold' => true] : []),
                    ]),
                ]);
                $booking->saveQuietly();

                foreach ($source->rooms as $room) {
                    $copy = $room->replicate();
                    $copy->cleaning_booking_id = $booking->id;
                    $copy->saveQuietly();
                }

                if ($group) {
                    DB::table('cleaning_supervisor_assignments')->insert([
                        'cleaning_booking_id' => $booking->id, 'supervisor_user_id' => $supervisor->id,
                        'active_slot' => 1, 'assigned_at' => $start->copy()->subDay(),
                        'created_at' => $start->copy()->subDay(), 'updated_at' => $confirmed,
                    ]);
                }

                $session = $hasSession ? $booking->sessions()->create([
                    'sequence' => 1, 'session_type' => 'standard', 'calculation_mode' => 'fixed',
                    'scheduled_date' => $start->toDateString(), 'scheduled_time' => $start->format('H:i:s'),
                    'duration_hours' => 2, 'required_workers' => count($team),
                    'supervision_mode' => $group ? 'supervisor' : 'worker',
                    'coverage_status' => 'fully_covered', 'status' => 'completed',
                    'base_price' => $base, 'travel_fee' => $travel, 'admin_margin_amount' => $margin,
                    'total_price' => $base + $travel + $margin, 'is_pricing_final' => ! $v3,
                    'payment_status' => 'pending', 'work_started_at' => $start,
                    'work_finished_at' => $finish, 'customer_completed_at' => $confirmed,
                ]) : null;

                foreach ($team as $worker) {
                    $assignments = $session?->workerAssignments() ?? $booking->workerAssignments();
                    $assignment = $assignments->make([
                        'worker_id' => $worker->id, 'status' => 'completed', 'accepted_at' => $start->copy()->subDay(),
                        'work_started_at' => $start, 'work_finished_at' => $finish,
                        'service_share_amount' => 100000, 'travel_fee' => 10000,
                        'admin_margin_amount' => 10000, 'worker_amount' => 110000, 'currency' => 'SYP',
                    ]);
                    $assignment->saveQuietly();
                }

                if ($rating !== null) {
                    if ($group) {
                        app(CleaningBookingReviewService::class)->submit($booking, (int) $customer->id, ['rating' => $rating, 'comment' => $comment]);
                    } else {
                        $payload = ['workerId' => $team[0]->id, 'rating' => $rating, 'comment' => $comment];
                        if ($session !== null) {
                            app(CleaningBookingSessionInteractionService::class)->submitReview($booking, $session, (int) $customer->id, $payload);
                        } else {
                            app(UserCleaningOrderService::class)->submitReview($booking, $payload);
                        }
                        WorkerCustomerRating::query()->create([
                            'booking_id' => $booking->id, 'booking_type' => $booking->getMorphClass(),
                            'cleaning_booking_session_id' => $session?->id,
                            'worker_id' => $team[0]->id, 'customer_id' => $customer->id,
                            'rating_type' => WorkerCustomerRatingType::WorkerToCustomer->value,
                            'rating' => 5, 'comment' => 'تعاون العميل وسهولة الوصول.',
                        ]);
                    }
                }
            }
        });
    }
}
