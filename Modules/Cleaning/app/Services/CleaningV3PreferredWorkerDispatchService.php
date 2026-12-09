<?php

declare(strict_types=1);

namespace Modules\Cleaning\Services;

use App\Jobs\NotifyEligibleWorkersNewOrderJob;
use App\Models\Worker;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Models\CleaningBookingSession;

/** Visit-scoped preference only: never reserves payment or bypasses worker eligibility. */
final class CleaningV3PreferredWorkerDispatchService
{
    /** Share the existing visit search window, preserving its operational cutoff. */
    private function windowEnd(CleaningBookingSession $visit, CarbonImmutable $started): ?CarbonImmutable
    {
        $cutoff = $visit->startsAt()?->utc()->subHour();
        return $cutoff === null ? null : $this->earlier(
            $started->addMinutes(CleaningV3VisitDispatchService::THRESHOLD_MINUTES),
            $cutoff,
        );
    }

    /** Absolute deadlines; scheduler delay must never extend either third. */
    public static function thirdDeadlines(CarbonImmutable $started, CarbonImmutable $end): ?array
    {
        $seconds = $end->getTimestamp() - $started->getTimestamp();
        if ($seconds < 3) {
            return null;
        }
        return [
            $started->addSeconds(intdiv($seconds, 3)),
            $started->addSeconds(intdiv(2 * $seconds, 3)),
        ];
    }

    /** Called under the visit lock when ordinary V3 dispatch opens. */
    public function initial(CleaningBookingSession $visit, CarbonImmutable $now): array
    {
        $ids = array_values(array_unique(array_map('intval', data_get($visit->booking->property_details, 'v3_preferred_worker_ids', []))));
        if ($ids === [] || $visit->remainingWorkerCount() === 0) {
            return [];
        }
        $limit = $this->windowEnd($visit, $now);
        $deadlines = $limit === null ? null : self::thirdDeadlines($now, $limit);
        if ($deadlines === null) {
            return [];
        }
        [$deadline, $decisionUntil] = $deadlines;
        return [
            'preferred_worker_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
            'preferred_phase' => 'waiting',
            'preferred_deadline_at' => $deadline,
            'preferred_decision_until' => $decisionUntil,
        ];
    }

    /** Non-preferred workers can fill only the seats not reserved for outstanding preferences. */
    public function allows(CleaningBookingSession $visit, Worker $worker): bool
    {
        $record = $this->record($visit);
        if ($record === null) {
            return true;
        }
        $phase = $this->phase($visit, $record, CarbonImmutable::now('UTC'));
        if (! in_array($phase, ['waiting', 'decision', 'replacement'], true)) {
            return true;
        }
        $missing = $this->missing($visit, $record);
        if (in_array($phase, ['waiting', 'replacement'], true) && in_array((int) $worker->id, $missing, true)) {
            return true;
        }
        if ($phase === 'decision' && in_array((int) $worker->id, $missing, true)) {
            return false;
        }
        return $visit->remainingWorkerCount() > count($missing);
    }

    /** Private customer projection; never include other customers' appointments. */
    public function customerState(CleaningBookingSession $visit): ?array
    {
        $record = $this->record($visit);
        if ($record === null || $record->preferred_phase === null) {
            return null;
        }
        $phase = $this->phase($visit, $record, CarbonImmutable::now('UTC'));
        $missing = $this->missing($visit, $record);
        $candidates = [];
        if ($phase === 'decision') {
            $candidates = app(CleaningV3CustomerPreferences::class)->history((int) $visit->booking->customer_id)
                ->whereNotIn('id', $this->ids($record))
                ->with(['media', 'user.media'])->get()->map(function (Worker $worker) use ($visit): ?array {
                    if (! $this->candidateAllowed($visit, $worker)) {
                        return null;
                    }
                    $window = app(WorkerBookingScheduleConflictService::class)->availabilityForDefinitions($worker, [[
                        'date' => $visit->scheduled_date->toDateString(),
                        'time' => substr((string) $visit->scheduled_time, 0, 5),
                        'hours' => (float) $visit->duration_hours,
                    ]]);
                    return [
                        'workerId' => (int) $worker->id,
                        'name' => (string) $worker->first_name,
                        'avatarUrl' => CleaningV3CustomerPreferences::avatarUrl($worker),
                        'available' => $window['available'],
                        'conflicts' => $window['conflicts'],
                    ];
                })->filter()->values()->all();
        }
        return [
            'phase' => $phase,
            'deadlineAt' => $record->preferred_deadline_at === null ? null : CarbonImmutable::parse($record->preferred_deadline_at, 'UTC')->toIso8601String(),
            'decisionUntil' => $record->preferred_decision_until === null ? null : CarbonImmutable::parse($record->preferred_decision_until, 'UTC')->toIso8601String(),
            'remainingPreferred' => min(count($missing), $visit->remainingWorkerCount()),
            'candidates' => $candidates,
        ];
    }

    /** Locks parent -> visit -> dispatch, in the same order as acceptance. */
    public function decide(CleaningBooking $booking, int $visitId, int $customerId, array $replacementIds): array
    {
        return DB::transaction(function () use ($booking, $visitId, $customerId, $replacementIds): array {
            $parent = CleaningBooking::query()->whereKey($booking->id)->where('customer_id', $customerId)
                ->where('contract_version', 'v3')->lockForUpdate()->firstOrFail();
            $visit = $parent->sessions()->whereKey($visitId)->lockForUpdate()->firstOrFail();
            $record = $this->record($visit, true);
            $now = CarbonImmutable::now('UTC');
            if ($record === null || $this->phase($visit, $record, $now) !== 'decision'
                || ! app(CleaningV3OperationalAdmissionPolicy::class)->approved($parent, $visit)) {
                throw ValidationException::withMessages(['decision' => 'انتهت مهلة اختيار العامل البديل.']);
            }
            if (count($replacementIds) > min(count($this->missing($visit, $record)), $visit->remainingWorkerCount())
                || count(array_unique($replacementIds)) !== count($replacementIds)
                || array_intersect($replacementIds, $this->ids($record)) !== []) {
                throw ValidationException::withMessages(['workerIds' => 'اختر عمالاً بدلاء مختلفين وبعدد المقاعد المتبقية.']);
            }
            $workers = app(CleaningV3CustomerPreferences::class)->history($customerId, $replacementIds)->with('user')->get();
            if ($workers->count() !== count($replacementIds) || $workers->contains(fn (Worker $worker) =>
                ! $this->candidateAllowed($visit, $worker)
                || app(WorkerBookingScheduleConflictService::class)->hasConflictForSession($worker, $visit))) {
                throw ValidationException::withMessages(['workerIds' => 'أحد العمال المختارين لم يعد متاحاً. حدّث القائمة.']);
            }
            $until = $this->windowEnd($visit, CarbonImmutable::parse($record->first_search_started_at, 'UTC'));
            $phase = $replacementIds !== [] && $until !== null && $until > $now ? 'replacement' : 'open';
            DB::table('cleaning_v3_visit_dispatches')->where('id', $record->id)->update([
                'preferred_phase' => $phase,
                'preferred_worker_ids' => json_encode($replacementIds, JSON_THROW_ON_ERROR),
                'preferred_deadline_at' => $phase === 'replacement' ? $until : null,
                'preferred_decision_until' => null,
                'updated_at' => $now,
            ]);
            $this->dispatchAfterCommit((int) $parent->id);
            return $this->customerState($visit);
        }, 3);
    }

    /** A late scheduler never restarts an expired window. */
    public function processDue(int $limit = 100): int
    {
        $now = CarbonImmutable::now('UTC');
        $ids = DB::table('cleaning_v3_visit_dispatches')
            ->whereNull('resolved_at')->whereIn('preferred_phase', ['waiting', 'decision', 'replacement'])
            ->where('preferred_deadline_at', '<=', $now)
            ->orderBy('preferred_deadline_at')->limit($limit)->pluck('cleaning_booking_session_id');
        $changed = 0;
        foreach ($ids as $id) {
            $changed += (int) DB::transaction(function () use ($id, $now): bool {
                $parentId = CleaningBookingSession::query()->whereKey($id)->value('cleaning_booking_id');
                if ($parentId === null) {
                    return false;
                }
                $parent = CleaningBooking::query()->whereKey($parentId)->lockForUpdate()->firstOrFail();
                $visit = $parent->sessions()->whereKey($id)->lockForUpdate()->firstOrFail();
                $record = $this->record($visit, true);
                if ($record === null || ! in_array($record->preferred_phase, ['waiting', 'decision', 'replacement'], true)) {
                    return false;
                }
                $phase = $this->phase($visit, $record, $now);
                if ($phase === $record->preferred_phase) {
                    return false;
                }
                DB::table('cleaning_v3_visit_dispatches')->where('id', $record->id)->update([
                    'preferred_phase' => $phase,
                    'preferred_deadline_at' => $phase === 'decision' ? $record->preferred_decision_until : null,
                    'updated_at' => $now,
                ]);
                if ($phase === 'decision') {
                    DB::table('cleaning_v3_dispatch_notice_intents')->insertOrIgnore([
                        'cleaning_v3_visit_dispatch_id' => $record->id,
                        'recipient_kind' => 'customer',
                        'event_key' => 'preferred_worker_decision',
                        'queued_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                } elseif ($phase === 'open' && ! $visit->isTerminal() && $visit->remainingWorkerCount() > 0) {
                    $this->dispatchAfterCommit((int) $parent->id);
                }
                return true;
            }, 3);
        }
        return $changed;
    }

    private function record(CleaningBookingSession $visit, bool $lock = false): ?object
    {
        $query = DB::table('cleaning_v3_visit_dispatches')->where('cleaning_booking_session_id', $visit->id);
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function phase(CleaningBookingSession $visit, object $record, CarbonImmutable $now): string
    {
        $phase = $record->preferred_phase ?? 'open';
        if ($visit->isTerminal() || $visit->remainingWorkerCount() === 0 || $this->missing($visit, $record) === []) {
            return 'open';
        }
        if ($phase === 'open') {
            return 'open';
        }
        if ($record->preferred_deadline_at === null || $now->lt(CarbonImmutable::parse($record->preferred_deadline_at, 'UTC'))) {
            return $phase;
        }
        if ($phase === 'waiting' && $record->preferred_decision_until !== null
            && $now->lt(CarbonImmutable::parse($record->preferred_decision_until, 'UTC'))) {
            return 'decision';
        }
        return 'open';
    }

    private function ids(object $record): array
    {
        return json_decode($record->preferred_worker_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }

    private function missing(CleaningBookingSession $visit, object $record): array
    {
        return array_values(array_diff($this->ids($record), $visit->acceptedWorkerAssignments()->pluck('worker_id')->map(fn ($id) => (int) $id)->all()));
    }

    private function candidateAllowed(CleaningBookingSession $visit, Worker $worker): bool
    {
        $gender = $visit->booking->gender_preference?->value ?? 'any';
        return (bool) $worker->is_active && ! (bool) $worker->is_suspended && (bool) $worker->user?->is_active
            && ($gender === 'any' || $worker->gender === $gender)
            && ! $visit->booking->excludesWorker((int) $worker->id)
            && $worker->acceptsBookingType($visit->booking)
            && ! $visit->workerAssignments()->where('worker_id', $worker->id)->exists();
    }

    private function earlier(CarbonImmutable $a, CarbonInterface $b): CarbonImmutable
    {
        return $a->lte($b) ? $a : CarbonImmutable::instance($b);
    }

    private function dispatchAfterCommit(int $bookingId): void
    {
        DB::afterCommit(static function () use ($bookingId): void {
            NotifyEligibleWorkersNewOrderJob::dispatch($bookingId);
        });
    }
}
