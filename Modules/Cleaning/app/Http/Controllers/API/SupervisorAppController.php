<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Controllers\API;

use App\Models\User;
use App\Support\SyrianPhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Cleaning\Enums\CleaningBookingStatus;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\SupervisedTeamService;

final class SupervisorAppController
{
    public function __construct(private readonly SupervisedTeamService $teams) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32'], 'password' => ['required', 'string']]);
        // Match the canonical number and legacy formats already supported by customer login.
        $user = User::query()->whereIn('phone', SyrianPhoneNumber::aliases($data['phone']))->first();
        if (! $user || ! Hash::check($data['password'], $user->password) || ! $user->is_active
            || ! $user->hasRole(SupervisedTeamService::ROLE)) {
            return $this->error('INVALID_CREDENTIALS', 'بيانات الدخول غير صحيحة أو الحساب غير مخول.', 422);
        }

        return response()->json(['data' => [
            'token' => $user->createToken('supervisor-app', ['supervisor'])->plainTextToken,
            'user' => ['id' => $user->id, 'name' => $user->name, 'phone' => $user->phone],
        ]]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->teams->assertSupervisor($request->user());

        return response()->json(['data' => [
            'id' => $user->id, 'name' => $user->name, 'phone' => $user->phone,
            'role' => 'supervisor', 'serverNow' => now()->toIso8601String(),
            'timezone' => config('app.timezone'),
        ]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->teams->assertSupervisor($request->user());
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['data' => ['loggedOut' => true]]);
    }

    public function home(Request $request): JsonResponse
    {
        $query = $this->teams->assignedQuery($request->user());
        $today = now()->toDateString();
        $nextCandidates = $this->forAppointmentDate(clone $query, $today, true)
            ->whereNotIn('status', [CleaningBookingStatus::Completed, CleaningBookingStatus::Cancelled])->get();
        $next = $nextCandidates->flatMap(fn (CleaningBooking $booking) => $this->appointmentRows($booking, $today, true))
            ->sortBy(fn (array $row) => ($row['scheduledDate'] ?? '').' '.($row['scheduledTime'] ?? ''))
            ->first();

        return response()->json(['data' => [
            'todayTotal' => $this->forAppointmentDate(clone $query, $today)->get()
                ->sum(fn (CleaningBooking $booking) => count($this->appointmentRows($booking, $today))),
            'inProgress' => (clone $query)->where('status', CleaningBookingStatus::InProgress)->count(),
            'awaitingHandover' => (clone $query)->where('status', CleaningBookingStatus::AwaitingCustomerCompletion)
                ->where(fn ($q) => $q->where('supervised_state', 'handover_pending')->orWhere('contract_version', 'v3'))->count(),
            'nextBooking' => $next,
            'serverNow' => now()->toIso8601String(), 'timezone' => config('app.timezone'),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'in:staffing,handover_pending,pending,worker_assigned,awaiting_start_verification,awaiting_worker_start_confirmation,in_progress,awaiting_customer_completion,time_extension_requested,partially_completed,under_dispute,completed,cancelled'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'search' => ['sometimes', 'string', 'max:50'],
            'perPage' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = $this->teams->assignedQuery($request->user());
        if (isset($data['status'])) {
            // The app's existing preparation and handover tabs are
            // presentation groups, not persisted booking enum values.
            if ($data['status'] === 'staffing') {
                $query->whereIn('status', [
                    CleaningBookingStatus::Pending,
                    CleaningBookingStatus::WorkerAssigned,
                    CleaningBookingStatus::AwaitingStartVerification,
                    CleaningBookingStatus::AwaitingWorkerStartConfirmation,
                ]);
            } elseif ($data['status'] === 'handover_pending') {
                $query->where('status', CleaningBookingStatus::AwaitingCustomerCompletion)
                    ->where(fn ($q) => $q->where('supervised_state', 'handover_pending')->orWhere('contract_version', 'v3'));
            } else {
                $query->where('status', $data['status']);
            }
        }
        if (isset($data['date'])) {
            $this->forAppointmentDate($query, $data['date']);
        }
        if (isset($data['search'])) {
            $query->where('booking_number', 'like', '%'.addcslashes($data['search'], '%_\\').'%');
        }
        $page = $query->orderBy('scheduled_date')->orderBy('scheduled_time')->orderBy('id')
            ->paginate((int) ($data['perPage'] ?? 15));

        return response()->json([
            'data' => $page->getCollection()->map(fn (CleaningBooking $booking): array => $this->teams->summary($booking))->all(),
            'meta' => ['currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function schedule(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $bookings = $this->forAppointmentDate($this->teams->assignedQuery($request->user()), $data['date'])->get();
        $rows = $bookings->flatMap(fn (CleaningBooking $booking) => $this->appointmentRows($booking, $data['date']))
            ->sortBy(fn (array $row) => ($row['scheduledTime'] ?? '').' '.str_pad((string) $row['id'], 12, '0', STR_PAD_LEFT))
            ->values()->all();

        return response()->json(['data' => $rows])->header('Cache-Control', 'private, no-store');
    }

    /** Legacy bookings keep their parent date; V3 calendars use real supervised visits. */
    private function forAppointmentDate(\Illuminate\Database\Eloquent\Builder $query, string $date, bool $upcoming = false): \Illuminate\Database\Eloquent\Builder
    {
        $operator = $upcoming ? '>=' : '=';
        return $query->where(function ($group) use ($date, $operator, $upcoming): void {
            $group->where(function ($legacy) use ($date, $operator): void {
                $legacy->where(fn ($contract) => $contract->whereNull('contract_version')->orWhere('contract_version', '!=', 'v3'))
                    ->whereDate('scheduled_date', $operator, $date);
            })->orWhere(function ($v3) use ($date, $operator, $upcoming): void {
                $v3->where('contract_version', 'v3')->whereHas('sessions', function ($visits) use ($date, $operator, $upcoming): void {
                    $visits->where(fn ($group) => $group
                        ->where('supervision_mode', \Modules\Cleaning\Models\CleaningBookingSession::SUPERVISION_MODE_SUPERVISOR)
                        ->orWhere('required_workers', '>', 1))
                        ->where('status', '!=', 'superseded')->whereDate('scheduled_date', $operator, $date);
                    if ($upcoming) {
                        $visits->whereNotIn('status', \Modules\Cleaning\Enums\CleaningBookingSessionStatus::terminalValues());
                    }
                });
            });
        });
    }

    /** One read-only calendar row per authorized visit, keeping the true booking identity. */
    private function appointmentRows(CleaningBooking $booking, string $date, bool $upcoming = false): array
    {
        $summary = $this->teams->summary($booking);
        if ($booking->contract_version !== 'v3') {
            return [$summary];
        }
        $rows = [];
        foreach ($summary['v3Visits'] as $visit) {
            $day = $visit['scheduledDate'] ?? null;
            if (! is_string($day) || ($upcoming ? $day < $date : $day !== $date)
                || ($upcoming && in_array($visit['status'], \Modules\Cleaning\Enums\CleaningBookingSessionStatus::terminalValues(), true))) {
                continue;
            }
            $row = $summary;
            $row['calendarExecutionId'] = $visit['visitId'];
            $row['scheduledDate'] = $day;
            $row['scheduledTime'] = $visit['scheduledTime'];
            $row['requiredWorkers'] = $visit['requiredWorkers'];
            $row['acceptedWorkers'] = $visit['acceptedWorkers'];
            $row['physicallyArrivedWorkers'] = $visit['physicallyArrivedWorkers'];
            $row['arrivedWorkers'] = $visit['customerVerifiedWorkers'];
            if (! isset($row['dailyBooking'])) {
                // Parent timing and capabilities are not a particular visit's.
                $row['scheduledStartAt'] = null;
                $row['scheduledEndAt'] = null;
                $row['originalScheduledEndAt'] = null;
                $row['durationMinutes'] = null;
                $row['workStartedAt'] = null;
                $row['workFinishedAt'] = null;
                $row['status'] = $visit['status'];
                $row['teamState'] = in_array($visit['status'], ['scheduled', 'worker_assigned'], true) ? 'staffing' : $visit['status'];
                $row['allowedActions'] = [];
                $row['v3Visits'] = [$visit];
                $row['v3VisitIds'] = [$visit['visitId']];
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public function show(Request $request, int $booking): JsonResponse
    {
        return response()->json(['data' => $this->teams->summary($this->teams->assignedBooking($request->user(), $booking))]);
    }

    public function attendance(Request $request, int $booking): JsonResponse
    {
        return response()->json(['data' => $this->teams->attendance($this->teams->assignedBooking($request->user(), $booking))]);
    }

    public function timeline(Request $request, int $booking): JsonResponse
    {
        $this->teams->assignedBooking($request->user(), $booking);
        $events = DB::table('cleaning_supervisor_activity')->where('cleaning_booking_id', $booking)
            ->orderByDesc('id')->limit(100)->get(['id', 'action', 'metadata', 'created_at']);

        return response()->json(['data' => $events]);
    }

    public function incidents(Request $request, int $booking): JsonResponse
    {
        $this->teams->assignedBooking($request->user(), $booking);
        $page = DB::table('cleaning_supervisor_incidents')->where('cleaning_booking_id', $booking)
            ->orderByDesc('id')->paginate(20, ['id', 'type', 'description', 'worker_assignment_id', 'status', 'created_at']);

        return response()->json(['data' => $page->items(), 'meta' => ['currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function createIncident(Request $request, int $booking): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:late,absent,withdrawn,quality,damage,other'],
            'description' => ['required', 'string', 'min:5', 'max:4000'],
            'workerAssignmentId' => ['nullable', 'integer'],
        ]);
        $id = DB::transaction(function () use ($request, $booking, $data): int {
            $order = $this->teams->assignedBooking($request->user(), $booking, true);
            $this->assertOpen($order);
            $this->assertWorkerAssignment($order, $data['workerAssignmentId'] ?? null);
            $id = DB::table('cleaning_supervisor_incidents')->insertGetId([
                'cleaning_booking_id' => $booking, 'supervisor_user_id' => $request->user()->id,
                'worker_assignment_id' => $data['workerAssignmentId'] ?? null,
                'type' => $data['type'], 'description' => $data['description'],
                'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->teams->activity($booking, $request->user()->id, 'incident_created', ['incidentId' => $id]);

            return $id;
        });

        return response()->json(['data' => ['id' => $id, 'status' => 'open']], 201);
    }

    public function replacementRequest(Request $request, int $booking): JsonResponse
    {
        $data = $request->validate(['workerAssignmentId' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:1500']]);
        $result = DB::transaction(function () use ($request, $booking, $data): array {
            $order = $this->teams->assignedBooking($request->user(), $booking, true);
            $this->assertOpen($order);
            $this->assertWorkerAssignment($order, $data['workerAssignmentId']);
            $pending = DB::table('cleaning_supervisor_replacements')->where('cleaning_booking_id', $booking)
                ->where('worker_assignment_id', $data['workerAssignmentId'])->where('status', 'pending')->first();
            if ($pending) {
                return ['id' => $pending->id, 'status' => 'pending'];
            }
            $id = DB::table('cleaning_supervisor_replacements')->insertGetId([
                'cleaning_booking_id' => $booking, 'supervisor_user_id' => $request->user()->id,
                'worker_assignment_id' => $data['workerAssignmentId'], 'reason' => $data['reason'],
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->teams->activity($booking, $request->user()->id, 'replacement_requested', ['requestId' => $id]);

            return ['id' => $id, 'status' => 'pending'];
        });

        return response()->json(['data' => $result], 201);
    }

    public function unavailable(Request $request, int $booking): JsonResponse
    {
        $this->teams->assignedBooking($request->user(), $booking);

        return $this->error('FEATURE_NOT_CONFIGURED', 'هذه الخطوة غير مفعلة بعد.', 409);
    }

    private function assertOpen(CleaningBooking $booking): void
    {
        abort_if(in_array($booking->status, [CleaningBookingStatus::Completed, CleaningBookingStatus::Cancelled], true), 409);
    }

    private function assertWorkerAssignment(CleaningBooking $booking, ?int $assignmentId): void
    {
        abort_if($assignmentId !== null && ! $booking->workerAssignments()->whereKey($assignmentId)->exists(), 422);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
